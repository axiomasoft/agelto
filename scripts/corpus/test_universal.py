"""Check sources and annotations independently of the application parser."""
import csv
import hashlib
import io
import json
from pathlib import Path
import unittest
import zipfile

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
