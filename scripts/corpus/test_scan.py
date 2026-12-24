import csv
import json
from pathlib import Path
import sqlite3
import tempfile
import unittest
from unittest.mock import patch

import scan


class ScanTest(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.root = Path(directory.name)
        self.file = self.root / 'docs.jsonl'
        self.out = self.root / 'out'

    def write(self, rows):
        with self.file.open('w') as source:
            for row in rows:
                print(json.dumps(row), file=source)

    def selected(self):
        with (self.out / 'candidates.csv').open() as source:
            return list(csv.DictReader(source))

    def test_full_corpus_excluded_and_untrusted_sizes_unknown(self):
        fixtures = json.loads(scan.MANIFEST.read_text())['fixtures']
        self.write([dict(id=i, title=f['original_filename'], sha256=f['sha256'], size_bytes=f['size_bytes'],
                         extension=f['source_format'], size_source='version') for i, f in enumerate(fixtures, 1)]
                   + [dict(id=1000, title='private.example', size_bytes=120, size_source='max_bytes'),
                      dict(id=1001, title='private.example', size_bytes=0, size_source='version')])
        report = scan.scan(self.file, self.out)
        self.assertEqual(len(fixtures), report['corpus_hits'])
        self.assertEqual(2, report['eligible'])
        self.assertEqual({'1000': '', '1001': '0'}, {r['id']: r['size'] for r in self.selected()})
        self.assertNotIn('private.example', (self.out / 'candidates.csv').read_text())

    def test_nested_archive_and_hash_deduplication(self):
        self.write([dict(id=1, title='Смета.zip', sha256='a'*64),
                    dict(id=2, title='Вложение.rar', parent_document_id=1),
                    dict(id=3, title='1.gge', parent_document_id=2, sha256='b'*64),
                    dict(id=4, title='Версия.zip', sha256='A'*64)])
        audit = self.root / 'audit'
        audit.write_text(json.dumps(dict(id=3, sha256='b'*64, signals=['same_hash_layout_drift'])))
        scan.scan(self.file, self.out, audit=audit)
        only, = self.selected()
        self.assertEqual(('1', '2', '2'), (only['id'], only['entries'], only['depth']))
        self.assertIn('child_same_hash_layout_drift', only['signals'])
        self.assertIn('child_format_gge', only['signals'])

    def test_resume_and_changed_input(self):
        self.write([dict(id=n, title=f'Приложение {n}.pdf') for n in range(1, 11)])
        with patch('scan.features', side_effect=[scan.features({}, None)]*3 + [InterruptedError]):
            with self.assertRaises(InterruptedError):
                scan.scan(self.file, self.out, batch=2)
        with sqlite3.connect(self.out / 'checkpoint.sqlite') as db:
            self.assertEqual((2,), db.execute('SELECT last_id FROM checkpoint').fetchone())
        # The mocked first two rows and the other eight each form a single family.
        result = scan.scan(self.file, self.out)
        self.assertEqual(10, result['documents'])
        self.assertEqual(2, result['selected']['count'])
        self.assertEqual(result, scan.scan(self.file, self.out, batch=1))
        self.write([])
        with self.assertRaises(ValueError):
            scan.scan(self.file, self.out)

    def test_control_and_caps(self):
        self.write([dict(id=n, title=f'ЛСР раздел {n}.xlsx',
                         procurements=[dict(id=n // 5 + 1, title='Ремонт', codes=['43.12'])])
                    for n in range(1, 1001)])
        report = scan.scan(self.file, self.out)
        self.assertEqual((20, 200), (report['control'], len(self.selected())))
        self.assertLessEqual(max(scan.Counter(int(r['id']) // 5 for r in self.selected()).values()), 2)
        self.assertEqual(report, scan.scan(self.file, self.root / 'again', batch=99))
        with self.assertRaises(ValueError):
            scan.scan(self.file, self.out, limit=201)


if __name__ == '__main__':
    unittest.main()
