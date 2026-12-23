"""Independent inventory checks. These tests inspect only metadata and trusted synthetic inputs."""
from copy import deepcopy
import io
import json
import struct
import unittest
from unittest.mock import patch
import zipfile

from structure import Unsafe
from universal_inputs import shared_book
from universal_profile import INVENTORY, ROOT, biff, describe, detect, differences, embedded_count, pdf


class LegacyProfileTest(unittest.TestCase):
    def test_all_sources_by_hash_and_only_safe_metadata(self):
        rows = json.loads(INVENTORY.read_text())['fixtures']
        manifest = json.loads((ROOT / 'estimates/manifest.json').read_text())['fixtures']
        self.assertEqual(len(rows), 51)
        self.assertEqual([(r['code'], r['sha256'], r['declared']) for r in rows],
                         [(r['code'], r['sha256'], r['source_format']) for r in manifest])
        for row in rows:
            self.assertIn(row['format'], ('xlsx', 'xls', 'doc', 'docx', 'pdf', 'jpg', 'rtf', 'gsfx'))
            parts = row['parts']
            self.assertGreater(len(parts), 0)
            self.assertEqual(len({p['address'] for p in parts}), len(parts))
            for part in parts:
                self.assertRegex(part['address'], r'^(?:(?:sheet|member|stream|image|page|rtf):[1-9][0-9]*|'
                                                  r'shared_strings|styles|document|data|workbook|word)$')
                for k, v in part.items():
                    if 'sha256' in k:
                        self.assertRegex(v, r'^[a-f0-9]{64}$')
                    elif k in ('first', 'last') and v is not None:
                        self.assertRegex(v, '^[A-Z]{1,3}[1-9][0-9]{0,6}$')
                    elif k == 'visibility':
                        self.assertIn(v, ('visible', 'hidden', 'veryHidden'))
                    elif k == 'points':
                        self.assertTrue(len(v) == 2 and all(type(n) in (int, float) for n in v))
                    elif k != 'address':
                        self.assertTrue(v is None or type(v) in (bool, int))

    @patch('universal_profile.command')
    def test_pdf_attachment_count_excludes_filenames_and_rejects_bad_headers(self, invoke):
        for count, reply in [(0, b'0 embedded files\n'), (1, b'1 embedded file\n1: private.xlsx\n')]:
            invoke.return_value = reply
            self.assertEqual(count, embedded_count(b'synthetic'))
            self.assertEqual(['pdfdetach', '-list'], invoke.call_args.args[0][:2])
        invoke.return_value = b'error\n0 embedded files\n'
        with self.assertRaises(Unsafe):
            embedded_count(b'synthetic')

    def test_addressed_changes_even_if_all_counts_match(self):
        data = shared_book()
        fmt, stats = detect(data)
        original = describe(data, fmt, stats)
        by_address = {p['address']: p for p in original}
        self.assertEqual('veryHidden', by_address['sheet:2']['visibility'])
        self.assertEqual(2, by_address['sheet:1']['formulas'])
        self.assertEqual(9, by_address['shared_strings']['strings'])
        with zipfile.ZipFile(io.BytesIO(data)) as z:
            parts = {k: z.read(k) for k in z.namelist()}
        changed = io.BytesIO()
        with zipfile.ZipFile(changed, 'w') as z:
            for key, value in parts.items():
                z.writestr(key, value.replace(b'1.250', b'1.240') if key.endswith('sheet2.xml') else value)
        before = dict(schema='test', image='none', fixtures=[dict(code='T', parts=original)])
        after = deepcopy(before)
        after['fixtures'][0]['parts'] = describe(changed.getvalue(), fmt, stats)
        self.assertEqual(['T/sheet:2'], differences(before, after))
        after['fixtures'][0]['parts'].reverse()
        self.assertIn('T/order', differences(before, after))

    def test_biff_uses_offsets_and_declared_sheet_order(self):
        def block(kind, body=b''):
            return struct.pack('<HH', kind, len(body)) + body
        data = (block(0x85, struct.pack('<IBB', 14, 1, 0)) + block(0x0a) +
                block(0x809, struct.pack('<HH', 0x600, 0x10)) +
                block(0x203, struct.pack('<HHHd', 12, 2, 0, 2)) + block(0x0a))
        sheet, = biff(data)
        self.assertEqual((14, 13, 13, 1, 'hidden'), tuple(sheet[k] for k in
                         ('offset', 'first_row', 'last_row', 'cells', 'visibility')))

    @patch('universal_profile.command')
    def test_pdf_no_text_page_requires_rendered_stamp(self, invoke):
        source = [b'Pages: 1\n', b'Page 1 rot: 90\n', b'<doc><page width="500" height="800"/></doc>']
        invoke.side_effect = source + [b'P5\n1 2\n255\n\xff\x00']
        page, = pdf(b'synthetic')
        self.assertTrue(page['no_text'])
        self.assertEqual(1, page['ink_pixels'])
        invoke.side_effect = source + [b'P5\n1 2\n255\n\xff']
        with self.assertRaises(Unsafe):
            list(pdf(b'synthetic'))
