"""In-process tests use only constructed, trusted fixtures. Actual originals always go through Docker."""
import io
import json
from pathlib import Path
import subprocess
import unittest
from unittest.mock import patch
import zipfile

from build_synthetic import document, sources, workbook
from structure import compare, describe, sandbox


def archive(parts):
    data = io.BytesIO()
    with zipfile.ZipFile(data, 'w', zipfile.ZIP_DEFLATED) as writer:
        for path, value in parts.items():
            writer.writestr(path, value)
    return data.getvalue()


class TestStructure(unittest.TestCase):
    def test_baseline_exact_and_near_match(self):
        sample = dict(sources())['EST-XLSX-VOR-004.xlsx']
        entry = describe(sample)
        verdict = compare(entry, {'ref': entry})
        self.assertEqual(('ref', 2, 1, 41, 0),
                         tuple(verdict[k] for k in ['exact', 'sheets', 'hidden', 'formulas', 'uncached']))
        self.assertEqual([dict(code='ref', text=1, layout=1, formulas=1)], verdict['nearest'])
        changed = archive({part: data.replace(b'<v>84</v>', b'<v>99</v>')
                           for part, data in self.members(sample).items()})
        verdict = compare(describe(changed), {'ref': entry})
        self.assertNotIn('exact', verdict)
        self.assertEqual(1, verdict['nearest'][0]['layout'])
        self.assertNotIn('Размеры', json.dumps(verdict, ensure_ascii=False))

    def members(self, data):
        with zipfile.ZipFile(io.BytesIO(data)) as source:
            return {name: source.read(name) for name in source.namelist()}

    def test_docx_no_raw_text(self):
        secret = 'redacted_private_value'
        entry = describe(document(('header', [[secret, 3, 4]], secret)))
        self.assertEqual('profiled', entry['stats']['status'])
        self.assertEqual(3, entry['stats']['cells'])
        self.assertNotIn(secret, json.dumps(entry))

    def test_formula_is_not_executed_and_embedding_not_read(self):
        parts = self.members(workbook(('sheet', [[('WEBSERVICE("https://private.invalid")', 0)]], [], 'visible')))
        parts['xl/embeddings/private.bin'] = b'not an object'
        parts['xl/vbaProject.bin'] = b'private'
        parts['xl/externalLinks/externalLink1.xml'] = b'<malformed'
        entry = describe(archive(parts))
        self.assertNotIn('private', json.dumps(entry))
        out = entry['stats']
        self.assertEqual((1, 1, True, 1), (out['formulas'], out['embeddings'], out['macros'], out['external_link_parts']))

    def test_document_type_declarations_rejected_even_in_utf16(self):
        parts = self.members(document(('title', [], 'note')))
        parts['word/document.xml'] = '<!DOCTYPE x [<!ENTITY x "private">]><x>&x;</x>'.encode('utf-16')
        self.assertEqual('doctype', describe(archive(parts))['stats']['reason'])

    def test_no_archive_expansion(self):
        data = archive({'private.zip': b'bad zip', 'inner/file.xlsx': b'bad xml'})
        out = describe(data)['stats']
        self.assertEqual(('inventory_only', 1, 2), (out['status'], out['nested_archives'], out['entries']))
        self.assertNotIn('private', json.dumps(out))
        for name, data in [('../private', b'example'), ('doc', bytes(500000))]:
            self.assertEqual('archive_risk', describe(archive({name: data}))['stats']['reason'])

    def test_pdf_geometry_and_empty_page(self):
        pages = b'<doc><page width="20" height="30"/><page width="30" height="20">' \
                b'<line xMin="1" xMax="9" yMin="4"><word>private</word></line></page></doc>'
        replies = [b'Pages: 2', b'Page    1 rot: 0\nPage    2 rot: 90', pages]
        with patch('structure.command', side_effect=replies):
            entry = describe(b'%PDF-1.7')
        out = entry['stats']
        self.assertEqual((2, 1, 1, 1), (out['pages'], out['rotated'], out['lines'], out['empty_text_pages']))
        self.assertNotIn('private', json.dumps(entry))

    def test_failed_readers_expose_no_diagnostics(self):
        with patch('structure.command', side_effect=subprocess.TimeoutExpired('private', 12)):
            entry = describe(b'%PDF-1.7')
        self.assertEqual('unreadable', entry['stats']['status'])
        self.assertNotIn('private', json.dumps(entry))

    def test_sandbox(self):
        args = type('Options', (), dict(file=Path(__file__), index=None, build_index=False, corpus=False))
        with patch('structure.subprocess.run') as run:
            sandbox(args)
        cmd = run.call_args.args[0]
        self.assertEqual(cmd[cmd.index('--network') + 1], 'none')
        self.assertTrue(all(k in cmd for k in ['--read-only', '--cpus', '--memory', '--pids-limit', '--tmpfs']))
        self.assertIn('nr_inodes=', cmd[cmd.index('--tmpfs') + 1])
        self.assertTrue(all(cmd[i + 1].endswith(',readonly') for i, k in enumerate(cmd) if k == '--mount'))


if __name__ == '__main__':
    unittest.main()
