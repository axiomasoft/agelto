import hashlib
import json
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

from review import review
from structure import describe, compare
from test_structure import archive


class ReviewTest(unittest.TestCase):
    def test_odf_runs_are_not_expanded(self):
        xml = b"""<root xmlns:t="urn:oasis:names:tc:opendocument:xmlns:table:1.0">
         <spreadsheet><t:table><t:table-row t:number-rows-repeated="1000000">
           <t:table-cell t:number-columns-repeated="16384" t:formula="1+2">
           <p>private material</p></t:table-cell></t:table-row></t:table></spreadsheet></root>"""
        data = archive({'mimetype': b'', 'META-INF/manifest.xml': b'', 'content.xml': xml})
        entry = describe(data)
        self.assertNotIn('private', json.dumps(entry))
        stats = entry['stats']
        self.assertEqual(('ods', 1, 1, 2, 1), tuple(stats[k] for k in
                         ('format', 'rows', 'cells', 'repetitions', 'formulas')))
        self.assertEqual(1, compare(entry, {'baseline': entry})['nearest'][0]['layout'])

    def test_ledger_requires_frozen_input_and_deduplicates(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            csv = root / 'candidates.csv'
            csv.write_text('id,family,reason\n' + ''.join(f'{i},group,risk\n' for i in range(1, 7)))
            (root / 'selection').write_text(hashlib.sha256(csv.read_bytes()).hexdigest() + ' online')
            objects = root / 'objects'
            objects.mkdir()
            reports, replies = [], [b'{}']
            for key in range(1, 5):
                data = f'<?xml version="1.0"?><row>these are five private words {key%3}</row>'.encode()
                entry = describe(data)
                sha = entry['stats']['sha256']
                if not (objects / sha).exists():
                    replies.append(json.dumps(entry).encode())
                (objects / sha).write_bytes(data)
                reports.append(dict(id=key, sha256=sha, bytes=len(data), status='received'))
            reports.append(dict(id=5, status='response_rejected'))
            (root / 'journal.jsonl').write_text(''.join(json.dumps(item) + '\n' for item in reports))
            with patch('review.sandbox', side_effect=replies) as runner:
                result = review(csv, root)
                self.assertEqual(4, runner.call_count)
            self.assertEqual(result['decisions'], dict(needs_source_review=1, similar_template=2, duplicate=1,
                                                      response_rejected=1, not_requested=1))
            self.assertNotIn('five private words', (root / 'review.jsonl').read_text())
            csv.write_text(csv.read_text().replace('risk', 'control'))
            with self.assertRaises(ValueError):
                review(csv, root)

    def test_nested_materials_match_only_with_both_hashes(self):
        from structure import nested_gge, Unsafe, verify_materials, xml
        data = (b'<root><Item><Material><Num>1</Num><Code>A</Code><Name>private</Name><Unit>kg</Unit>'
                b'<Consumption>3</Consumption><PriceTotalCur>6</PriceTotalCur></Material></Item></root>')
        inner = archive({'a.gge': data})
        outer = archive({'b.zip': inner})
        plan = [(len(v), hashlib.sha256(v).hexdigest()) for v in (inner, data)]
        out = nested_gge(outer, plan)
        self.assertEqual(1, out['stats']['roles']['Material'])
        self.assertNotIn('private', json.dumps(out))
        with self.assertRaises(Unsafe):
            nested_gge(outer, [plan[0], (len(data), '0' * 64)])
        with patch('structure.command', side_effect=[b'[]', b'["1","private","A","kg","3","6"]']):
            verified = verify_materials(data, xml(data).findall('.//Item'))
        self.assertEqual(dict(material_rows=1, matched_image=0, matched_checkout=1), verified)

    def test_no_json_names_or_values(self):
        entry = describe(b'{"private-key": "private-value"}')
        self.assertEqual(1, entry['stats']['entries'])
        self.assertNotIn('private', json.dumps(entry))

    def test_header_only(self):
        with patch('structure.command', return_value=b'[4000,3000]'):
            out = describe(b'BMprivate')['stats']
        self.assertEqual(('inventory_only', 12_000_000), (out['status'], out['pixels']))

    def test_whole_archives_within_shared_limit(self):
        from attachments import plan
        from structure import attachments, Unsafe
        archive_data = archive({'a': b'first', 'b': b'second'})
        row = dict(structure=describe(archive_data)['stats'], same_sha=True)
        eligible = [dict(row, same_sha=False), row, row]
        self.assertEqual([(row, 2)], list(plan(eligible, 3)))
        self.assertEqual([], list(plan(eligible, 1)))
        self.assertEqual(2, len(attachments(archive_data, 2)))
        with self.assertRaises(Unsafe):
            attachments(archive_data, 1)
        with self.assertRaises(Unsafe):
            attachments(archive({'../a': b'test'}), 1)


if __name__ == '__main__':
    unittest.main()
