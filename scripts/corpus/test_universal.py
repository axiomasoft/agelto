"""Check sources and annotations independently of the application parser."""
import csv
from copy import deepcopy
import hashlib
import io
import json
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch
import zipfile

import universal
from universal_inputs import compress, inventory
from wave2 import COLUMNS, SLOTS

ROOT = Path(__file__).resolve().parents[2]
CORPUS = ROOT / 'resources/corpus'
BASE = CORPUS / 'common'


def read(path):
    return json.loads(path.read_text(encoding='utf-8'))


class CommonCorpusTest(unittest.TestCase):
    def test_sources_and_families(self):
        entries = read(BASE / 'manifest.json')['fixtures']
        hashes = {r['sha256'] for r in read(CORPUS / 'estimates/manifest.json')['fixtures']}
        sources = dict(inventory())
        families = {}
        for family, group in read(BASE / 'splits.json').items():
            self.assertIn(group['split'], ('tune', 'holdout'))
            if group.get('hard'):
                self.assertEqual(group['split'], 'holdout')
            for code in group['members']:
                self.assertNotIn(code, families)
                families[code] = family
        for item in entries:
            code = item['code']
            name = code + '.' + item['source_format']
            raw = sources.pop(name)
            self.assertEqual(item['source_path'], f'sources/{name}.gz')
            self.assertEqual((BASE / item['source_path']).read_bytes(), compress(raw))
            self.assertEqual(len(raw), item['size_bytes'])
            digest = hashlib.sha256(raw).hexdigest()
            self.assertEqual(digest, item['sha256'])
            self.assertNotIn(digest, hashes)
            hashes.add(digest)
            self.assertEqual(item['gold'], f'gold/{code}.json')
            self.assertTrue(item['analyses'])
            self.assertEqual(item['analyses'], sorted(str(p.relative_to(CORPUS))
                                                     for p in CORPUS.glob(f'*/{code}.json')))
            family = families.pop(code)
            for path in [BASE / item['gold'], *(CORPUS / p for p in item['analyses'])]:
                annotation = read(path)
                self.assertEqual((annotation['id'], annotation['family']), (code, family))
        self.assertFalse(families or sources)

    def test_nested_archive_failure_and_duplicate(self):
        data = dict(inventory())
        with zipfile.ZipFile(io.BytesIO(data['MIX-ZIP-001.zip'])) as archive:
            member = read(BASE / 'gold/MIX-ZIP-001.json')['parts'][0]
            body = archive.read(member['name'])
            self.assertEqual(body, data[member['target'] + '.xlsx'])
            self.assertEqual((len(body), hashlib.sha256(body).hexdigest()), (member['bytes'], member['sha256']))
        parts = read(BASE / 'gold/ARC-ZIP-001.json')['parts']
        with zipfile.ZipFile(io.BytesIO(data['ARC-ZIP-001.zip'])) as outer:
            embedded = outer.read(parts[0]['name'])
            self.assertEqual(hashlib.sha256(embedded).hexdigest(), parts[0]['sha256'])
            with zipfile.ZipFile(io.BytesIO(embedded)) as nested:
                with self.assertRaisesRegex(zipfile.BadZipFile, 'CRC'):
                    nested.read(parts[1]['name'])
                intact = nested.read(parts[2]['name'])
            self.assertEqual(intact, outer.read(parts[3]['name']))
            self.assertEqual(hashlib.sha256(intact).hexdigest(), parts[2]['sha256'])

    def test_offline_only_selection(self):
        def records(name):
            with (ROOT / 'docs/dev' / name).open(encoding='utf-8') as source:
                return list(csv.DictReader(source))

        rows = records('corpus-wave2.csv')
        plans = records('corpus-wave2-plans.csv')
        seen = [r for r in records('corpus-discovery-candidates.csv') if r['status']]
        self.assertEqual(list(rows[0]), COLUMNS)
        self.assertEqual([int(r['rank']) for r in rows], list(range(1, 49)))
        for key in ('id', 'family'):
            self.assertEqual(len({r[key] for r in rows}), len(rows))
            self.assertFalse({r[key] for r in rows} & {r[key] for r in seen})
        for row in rows:
            self.assertEqual(row['size'] == '', row['origin'] == 'unknown')
            self.assertIn(row['gap'], SLOTS)
        self.assertEqual([r['id'] for r in rows], [p['id'] for p in plans])
        self.assertEqual({p['status'] for p in plans}, {'planned_offline'})


class SourceEvidenceTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.corpus = universal.load()

    def test_legacy_index_and_overlays(self):
        self.assertEqual(len(self.corpus), 71)
        self.assertEqual(sum(item['legacy'] for item in self.corpus.values()), 51)
        self.assertEqual(sum('labels' in item for item in self.corpus.values()), 29)
        self.assertEqual([sum(item['split'] == s for item in self.corpus.values() if item['legacy'])
                          for s in ('tune', 'holdout', 'unscored')], [7, 25, 19])
        self.assertEqual(sum(item['hard'] for item in self.corpus.values() if item['legacy']), 22)
        self.assertEqual(self.corpus['NEG-XLSX-SPEC-001']['labels'][0]['forbid'], ['estimate', 'contract_draft'])
        self.assertEqual(self.corpus['EST-XLSX-KS2-004']['labels'][0]['total'], 1400)

    def test_damaged_body_and_traversal(self):
        item = self.corpus['REQ-TXT-001']
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            p = root / 'common' / item['source_path']
            p.parent.mkdir(parents=True)
            p.write_bytes(compress(b'!' * item['size_bytes']))
            with self.assertRaisesRegex(ValueError, 'checksum'):
                universal.load_body(root, item, False)
            with self.assertRaises(ValueError):
                universal.load_body(root, {**item, 'source_path': '../outside'}, False)

    def test_family_leak_and_wrong_archive_target(self):
        def changed(path):
            data = read(path)
            if path.name == 'splits.json':
                data['graphic-scan']['members'].append('MIX-PDF-001')
            return data
        with patch.object(universal, 'read', changed), self.assertRaisesRegex(ValueError, 'duplicate split'):
            universal.load()
        packages = read(BASE / 'packages.json')
        packages[0]['sources'][2]['code'] = 'MIX-PDF-001'
        with self.assertRaisesRegex(ValueError, 'wrong parent'):
            universal.verify_packages(packages, self.corpus)

    def test_sheet_omission_and_value_kind(self):
        for code in ('MIX-XLSX-001', 'SPEC-XLSX-002'):
            entry = self.corpus[code]
            structure = deepcopy(entry['structure'])
            if code == 'MIX-XLSX-001':
                structure['parts'].pop()
            else:
                structure['parts'][0]['rows']['3'][3]['cache'] = 0
            with self.subTest(code=code), self.assertRaisesRegex(ValueError, 'sheet count|D3'):
                universal.verify_source('xlsx', universal.load_body(CORPUS, entry, False), structure, self.corpus)

    def test_bad_address_wrong_fact_and_empty_region(self):
        entry = self.corpus['MIX-XLSX-001']
        for change in ({'address': 'sheet:1!A500'}, {'address': 'sheet:3!A3'}, {'days': 11}):
            labels = deepcopy(entry['labels'])
            labels[0]['regions'][0]['rows'][0].update(change)
            with self.subTest(change=change), self.assertRaises(ValueError):
                universal.verify_facts(entry['structure'], labels)
        labels = deepcopy(entry['labels'])
        labels[0]['regions'][0]['rows'] = []
        with self.assertRaisesRegex(ValueError, 'empty region'):
            universal.verify_facts(entry['structure'], labels)

    def test_signed_rounding_and_equal_totals(self):
        entry = self.corpus['MAT-GGE-001']
        labels = deepcopy(entry['labels'])
        labels[0]['regions'][0]['rows'][1]['amount'] = -0.62
        structure = deepcopy(entry['structure'])
        structure['parts'][1]['fields']['PriceTotalCur'] = '-0.62'
        with self.assertRaisesRegex(ValueError, 'Material'):
            universal.verify_facts(structure, labels)
        packages = read(BASE / 'packages.json')
        packages[1]['expected_total'] = 600
        with self.assertRaisesRegex(ValueError, 'training-B'):
            universal.verify_packages(packages, self.corpus)

    def test_dictionary_styles_scale_and_hidden_geometry(self):
        entry = self.corpus['RATE-XLSX-001']
        body = universal.load_body(CORPUS, entry, False)
        for key, value in [('shared_strings', []), ('rich_runs', {}), ('num_formats', {'164': '0.00'}),
                           ('style_num_formats', [0, 0])]:
            structure = deepcopy(entry['structure'])
            structure[key] = value
            with self.subTest(key=key), self.assertRaises(ValueError):
                universal.verify_source('xlsx', body, structure, self.corpus)
        for field, value in [('shared_refs', {'B1': 5, 'A2': 6}), ('hidden_rows', []), ('styles', {}),
                             ('raw_numbers', {'B2': '1.25'})]:
            structure = deepcopy(entry['structure'])
            structure['parts'][1][field] = value
            with self.subTest(field=field), self.assertRaises(ValueError):
                universal.verify_source('xlsx', body, structure, self.corpus)

    def test_resource_owner_and_report_totals(self):
        entry = self.corpus['EST-XLSX-LSR-006']
        labels = deepcopy(entry['labels'])
        labels[0]['regions'][0]['resources'][2]['owner'] = 'sheet:1!A3:F3'
        with self.assertRaisesRegex(ValueError, 'resource owner'):
            universal.verify_facts(entry['structure'], labels)
        entry = self.corpus['EST-DOCX-COM-001']
        labels = deepcopy(entry['labels'])
        labels[0]['regions'][0]['total_address'] = 'page:1/block:4'
        with self.assertRaisesRegex(ValueError, 'subtotal'):
            universal.verify_facts(entry['structure'], labels)

    def test_hidden_dimensions_and_schedule_arithmetic(self):
        entry = self.corpus['EST-XLSX-VOR-004']
        structure = deepcopy(entry['structure'])
        self.assertEqual(82, len(structure['links']))
        structure['links'][-1][1] = 'sheet:2!C41'
        with self.assertRaisesRegex(ValueError, 'D43'):
            universal.verify_facts(structure, entry['labels'])
        entry = self.corpus['TIME-XLSX-001']
        labels = deepcopy(entry['labels'])
        labels[1]['regions'][0]['rows'][1]['days'] = 5
        with self.assertRaisesRegex(ValueError, 'D4'):
            universal.verify_facts(entry['structure'], labels)

    def test_same_product_cannot_swap_price_and_quantity(self):
        entry = self.corpus['RATE-XLSX-001']
        labels = deepcopy(entry['labels'])
        row = labels[0]['regions'][0]['rows'][0]
        row['quantity'], row['price'] = row['price'], row['quantity']
        with self.assertRaisesRegex(ValueError, 'D3'):
            universal.verify_facts(entry['structure'], labels)

    def test_continuations_and_rejected_counterexample(self):
        for code in ('CONT-PDF-001', 'CONT-RTF-001', 'CONT-DOCX-001'):
            entry = self.corpus[code]
            self.assertEqual(('tune', 'continued-works'), (entry['split'], entry['family']))
            labels = deepcopy(entry['labels'])
            labels[0]['regions'][0]['carry'] += 1
            with self.subTest(code=code), self.assertRaisesRegex(ValueError, 'carry'):
                universal.verify_facts(entry['structure'], labels)
        entry = self.corpus['NEG-RTF-001']
        labels = deepcopy(entry['labels'])
        labels[0]['forbid'].remove('estimate')
        with self.assertRaisesRegex(ValueError, 'forbidden estimate'):
            universal.verify_facts(entry['structure'], labels)

    def test_rtf_requires_explicit_page_breaks_and_literal_text(self):
        entry = self.corpus['CONT-RTF-001']
        body = universal.load_body(CORPUS, entry, False)
        for changed in (body.replace(b'\\page ', b'\\par '), body.replace(b'1,5', b'1,6'),
                        body.replace(b'1,5', b'\\field ')):
            with self.assertRaisesRegex(ValueError, 'rtf'):
                universal.verify_source('rtf', changed, entry['structure'], self.corpus)
