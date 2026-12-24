"""Independent replay evidence on synthetic sheets. No original workbooks are used."""
import hashlib
import io
import json
from pathlib import Path
from tempfile import TemporaryDirectory
import unittest
from unittest.mock import Mock, patch
import zipfile

from build_synthetic import workbook
from rar_review import inspect_book, validate_proof
from structure import Unsafe
from worksheet_proof import worksheet_proof, xml_proof


def parts():
    body = workbook(('Visible', [[1]], [], 'visible'), ('Second', [[2]], [], 'hidden'))
    with zipfile.ZipFile(io.BytesIO(body)) as source:
        return {key: source.read(key) for key in source.namelist()}


def pack(entries):
    data = io.BytesIO()
    with zipfile.ZipFile(data, 'w') as z:
        for name, body in entries.items():
            z.writestr(name, body)
    return data.getvalue()


def check(entries):
    with zipfile.ZipFile(io.BytesIO(pack(entries))) as archive:
        return worksheet_proof(archive)


class TestWorksheetProof(unittest.TestCase):
    def test_order_types_and_empty_elements(self):
        entries = parts()
        rel = 'xl/_rels/workbook.xml.rels'
        entries[rel] = entries[rel].replace(b'worksheets/sheet1.xml', b'/xl/worksheets/alt.xml')
        entries['xl/worksheets/alt.xml'] = entries.pop('xl/worksheets/sheet1.xml').replace(
            b'<c r="A1"><v>1</v></c>', (
                '<c r="A1" s="3" t="inlineStr"><is><r><t>я/</t></r><r><t>&amp;\u2028!</t></r></is></c>'
                '<c r="B1"><f si="0" t="shared">A2/2</f><v>0</v></c>'
                '<c r="C1"><f si="0" t="shared"/><v/></c>'
                '<c r="D1"/><c r="E1"><f>1+2</f></c>'
            ).encode())
        # Deliberately place sheet2 first in the workbook, not in the ZIP directory.
        book = 'xl/workbook.xml'
        entries[book] = entries[book].replace(b'rId1', b'x').replace(b'rId2', b'rId1').replace(b'id="x"', b'id="rId2"')
        raw = (
            '[1,"A1","n","0",null,"2",null]\n'
            '[2,"A1","inlineStr","3",null,"я/&\u2028!",null]\n'
            '[2,"B1","n","0","A2/2","0","0"]\n'
            '[2,"C1","n","0","","","0"]\n'
            '[2,"D1","n","0",null,null,null]\n'
            '[2,"E1","n","0","1+2",null,null]\n'
        ).encode()
        names, stats = check(entries)
        self.assertEqual(names, ['Visible', 'Second'])
        self.assertEqual(stats, dict(frames_cells=6, frames_formulas=3, frames_bytes=len(raw),
                                     frames_digest=hashlib.sha256(raw).hexdigest()))

    def test_formula_addresses_separate_empty_cache_zero_and_literal_errors(self):
        entries = parts()
        sheet = 'xl/worksheets/sheet1.xml'
        entries[sheet] = entries[sheet].replace(b'<c r="A1"><v>1</v></c>', (
            b'<c r="A1"><f>0</f><v>0</v></c><c r="B1"><f si="0" t="shared"/><v/></c>'
            b'<c r="C1" t="e"><v>#N/A</v></c><c r="D1" t="e"><f>1/0</f><v>#DIV/0!</v></c>'
            b'<c r="E1" t="e"><f>1/0</f></c>'))
        with zipfile.ZipFile(io.BytesIO(pack(entries))) as archive:
            _, stats = worksheet_proof(archive, formula_check=True)
        expected = b'sheet:1!A1\t110\nsheet:1!B1\t100\nsheet:1!C1\t011\nsheet:1!D1\t111\nsheet:1!E1\t101\n'
        self.assertEqual(stats['inspection'], dict(cached=2, uncached=2, literal_errors=1,
                                                   cached_errors=1, uncached_errors=1,
                                                   digest=hashlib.sha256(expected).hexdigest()))

    def test_resolved_dictionary_hashes_indices_text_and_physical_addresses(self):
        entries = parts()
        entries['xl/sharedStrings.xml'] = (
            '<sst><si><t> А </t></si><si><r><t>К</t></r><r><t>Б</t></r>'
            '<rPh><t>ignored</t></rPh></si></sst>').encode()
        sheet = 'xl/worksheets/sheet1.xml'
        entries[sheet] = entries[sheet].replace(
            b'<c r="A1"><v>1</v></c>', b'<c r="A1" t="s"><v>1</v></c><c r="B1" t="s"><v>0</v></c>')
        a, b = [hashlib.sha256(v.encode()).digest() for v in (' А ', 'КБ')]
        digest = hashlib.sha256(a + b + b'sheet:1!A1\0' + b + b'sheet:1!B1\0' + a).hexdigest()
        with zipfile.ZipFile(io.BytesIO(pack(entries))) as archive:
            _, stats = worksheet_proof(archive, resolve=True)
        self.assertEqual(stats['resolved'], dict(dictionary=2, references=2, resolved_digest=digest))
        entries[sheet] = entries[sheet].replace(b'<v>1</v>', b'<v>2</v>')
        with zipfile.ZipFile(io.BytesIO(pack(entries))) as archive, self.assertRaises(Unsafe):
            worksheet_proof(archive, resolve=True)

    def test_unsafe_xml_and_relationships(self):
        rel = 'xl/_rels/workbook.xml.rels'
        sheet = 'xl/worksheets/sheet1.xml'
        for part, before, after in (
                (rel, b'worksheets/sheet1.xml', b'../sheet1.xml'),
                (rel, b'worksheets/sheet2.xml', b'worksheets/sheet1.xml'),
                (rel, b'Target=', b'TargetMode="External" Target='),
                (rel, b'<Relationships ', b'<!DOCTYPE Relationships><Relationships '),
                (sheet, b'<c r="A1">', b'<c r="A1"/><c r="A1">')):
            data = parts()
            data[part] = data[part].replace(before, after)
            with self.subTest(part=part, after=after), self.assertRaises(Unsafe):
                check(data)

    def test_inspect_exposes_only_counts_and_requires_complete_proof(self):
        entries = parts()
        body = pack(entries)
        _, expected = check(entries)
        proof = dict(packed_bytes=99, catalog=2, complete=2, observed=2, observed_formulas=0, frames_complete=1, **expected)
        with TemporaryDirectory() as sandbox, patch('rar_review.Path', return_value=Path(sandbox) / 'book'), \
                patch('rar_review.subprocess.run') as invoke:
            for changes in ({}, {'frames_digest': '0' * 64}, {'frames_complete': 0},
                            {'frames_cells': 1}, {'frames_formulas': 1}, {'frames_bytes': 1}):
                def process(command, **kwargs):
                    staged = Path(sandbox) / 'book'
                    if command[-1] == 'write':
                        self.assertEqual(body, staged.read_bytes())
                        return Mock(stdout=b'{"index":{"blocks":[]}}')
                    self.assertEqual('restore', command[-1])
                    self.assertFalse(staged.exists())
                    self.assertEqual(json.loads(kwargs['input']), {
                        'sha256': hashlib.sha256(body).hexdigest(), 'index': {'blocks': []}, 'sheets': 2})
                    return Mock(stdout=json.dumps(proof | changes).encode())

                invoke.side_effect = process
                result = inspect_book(body)
                self.assertEqual(int(not changes), result['frames_verified'])
                self.assertTrue(all(type(v) is int for v in result.values()))
                self.assertNotIn('frames_digest', result)

    def test_damaged_or_unverified_review_cannot_replace_the_last_summary(self):
        plan = dict(members=1, size=100)
        row = dict(profiled=1, frames_verified=1, frames_complete=1, sheets=2, catalog=2,
                   bytes=100, sha256='a' * 64)
        validate_proof([row], plan)
        for change in (dict(frames_verified=0), dict(profiled=0), dict(catalog=1),
                       dict(bytes=90), dict(filename='private'), dict(sha256='invalid')):
            with self.subTest(change=change), self.assertRaises(ValueError):
                validate_proof([row | change], plan)


def xml_stats(entries):
    with zipfile.ZipFile(io.BytesIO(pack(entries))) as archive:
        return xml_proof(archive)


class TestXmlProof(unittest.TestCase):
    def test_zip_order_nested_relationships_and_raw_bytes(self):
        entries = {
            'docProps/foo.xml': b'<ignored/>',
            'xl/media/opaque.bin': b'not XML',
            'xl/worksheets/_rels/test.xml.ReLs': b'<Relationships/>',
            'xl/test.XML': b'<test>\r\n</test>',
        }
        expected = (b'xl/worksheets/_rels/test.xml.ReLs\0' + hashlib.sha256(b'<Relationships/>').hexdigest().encode()
                    + b'\nxl/test.XML\0' + hashlib.sha256(b'<test>\r\n</test>').hexdigest().encode() + b'\n')
        proof = xml_stats(entries)
        self.assertEqual(hashlib.sha256(expected).hexdigest(), proof['xml_digest'])
        self.assertEqual(len(b'<Relationships/><test>\r\n</test>'), proof['xml_bytes'])
        self.assertEqual(2, proof['xml_count'])
        self.assertNotEqual(proof, xml_stats(dict(reversed(entries.items()))))
        self.assertNotEqual(proof, xml_stats(entries | {'xl/test.XML': b'<test>\n</test>'}))

    def test_physical_counts_and_indices_even_if_tables_come_last(self):
        from universal_inputs import shared_book
        with zipfile.ZipFile(io.BytesIO(shared_book())) as archive:
            entries = {n: archive.read(n) for n in reversed(archive.namelist())}
        proof = xml_stats(entries)
        self.assertEqual((9, 11, 1, 2, 4, 1, 1, 1),
                         tuple(proof[k] for k in ('shared_strings', 'shared_refs', 'rich_strings', 'style_count',
                                                  'style_refs', 'custom_formats', 'hidden_column_ranges', 'xml_merges')))
        sheet = 'xl/worksheets/sheet1.xml'
        entries['xl/sharedStrings.xml'] = entries['xl/sharedStrings.xml'].replace(b'uniqueCount="9"', b'uniqueCount="30"')
        entries['xl/styles.xml'] = entries['xl/styles.xml'].replace(b'count="2"', b'count="30"')
        for before, after in [(b's="1"', b's="2"'), (b'<v>8</v>', b'<v>9</v>'),
                              (b'<v>8</v>', b'<v>-1</v>'), (b'<v>8</v>', b'<v/>')]:
            with self.subTest(after=after), self.assertRaises(Unsafe):
                xml_stats(entries | {sheet: entries[sheet].replace(before, after)})

    def test_ambiguous_paths_unsafe_xml_and_empty_inventory(self):
        for entries in ({'xl/../test.xml': b'<t/>'}, {'xl/a.xml': b'<a/>', 'xl/A.xml': b'<b/>'},
                        {'xl/theme/test.xml': b'<!DOCTYPE t><t/>'}, {'xl/media/pic.bin': b'opaque'}):
            with self.subTest(entries=entries), self.assertRaises(Unsafe):
                xml_stats(entries)
