"""Synthetic, local receipts and listing bytes only. No worker or transport."""
import hashlib
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

import rar_review
import wave_guard as guard


RAR = b'Rar!\x1a\x07\x01\x00'


def receipt(row):
    return dict(id=int(row['id']), family=row['family'], attempts=1, http=200, cost=None,
                status='received', elapsed_ms=12, bytes=int(row['size']), sha256='a' * 64,
                same_name=True, same_container=True, same_sha=True, same_size=True)


def failed(row):
    return dict(id=int(row['id']), family=row['family'], attempts=1, http=None,
                status='attempts_exhausted', elapsed_ms=12, cost=None)


class WaveBudgetTest(unittest.TestCase):
    def setUp(self):
        self.plan = list(guard._selection().values())

    def test_closed_wave_reserves_unknown_response_and_next_full_send(self):
        rows = [receipt(r) for r in self.plan[:3]]
        self.assertTrue(guard.available(rows, 110, 100))
        self.assertTrue(guard.available([failed(self.plan[3])], 110, 100))
        rows.append(failed(self.plan[3]))
        self.assertFalse(guard.available(rows, 110, 100))
        self.assertFalse(guard.available(rows, 10000, 100))
        with self.assertRaises(ValueError):
            guard.available(rows + [receipt(self.plan[4])], 110, 100)

    def test_bad_journal_is_not_an_offline_permit_even_after_expiry(self):
        clean = receipt(self.plan[0])
        for field in ('same_size', 'same_sha', 'same_name', 'same_container'):
            for value in (False, 1, 'true', None):
                with self.subTest(field=field, value=value), self.assertRaises(ValueError):
                    guard.available([dict(clean, **{field: value})], 10000, 100)
        for field in ('id', 'attempts', 'family', 'elapsed_ms', 'http', 'status', 'sha256', 'bytes',
                      'same_size', 'same_sha', 'same_name', 'same_container'):
            invalid = clean.copy()
            del invalid[field]
            with self.subTest(field=field), self.assertRaises(ValueError):
                guard.available([invalid], 10000, 100)
        for bad in (dict(id=True), dict(id=0), dict(id='1'), dict(family='other'), dict(attempts=True),
                    dict(attempts=1.0), dict(attempts=0), dict(attempts=2), dict(attempts=-1),
                    dict(bytes=0), dict(bytes=-1), dict(bytes=True), dict(bytes=clean['bytes'] + 1),
                    dict(bytes=guard.MAX_OBJECT + 1), dict(sha256='G' * 64), dict(sha256='c' * 63),
                    dict(http=403), dict(http=200.0), dict(elapsed_ms=-1), dict(elapsed_ms=True),
                    dict(deferrals=False), dict(deferrals=-1), dict(deferrals=10**9), dict(status='unknown')):
            with self.subTest(bad=bad), self.assertRaises(ValueError):
                guard.available([dict(clean, **bad)], 10000, 100)
        for rows in ([clean, clean], [None], [{}], None):
            with self.assertRaises(ValueError):
                guard.available(rows, 10000, 100)

    def test_only_explicit_unsent_rate_limit_can_defer(self):
        failure = failed(self.plan[0])
        for bad in (dict(attempts=0), dict(attempts=None), dict(http=0), dict(http=429),
                    dict(status='rate_limit'), dict(status='unknown'), dict(status='response_rejected'),
                    dict(status='challenge'), dict(bytes=0), dict(same_sha=False), dict(sha256='a' * 64)):
            with self.subTest(bad=bad), self.assertRaises(ValueError):
                guard.available([dict(failure, **bad)], 110, 100)
        delay = dict(failure, attempts=0, status='rate_limit', deferrals=3)
        self.assertTrue(guard.available([delay], 110, 100))
        with self.assertRaises(ValueError):
            guard.available([delay, receipt(self.plan[1])], 110, 100)
        dependencies = [dict(failed(r), attempts=0, status='dependency_unavailable') for r in self.plan[:3]]
        self.assertTrue(guard.available(dependencies[:2], 110, 100))
        self.assertFalse(guard.available(dependencies, 110, 100))

    def test_clock_and_exact_byte_boundaries(self):
        self.assertTrue(guard.available([], 7179.9, 100))
        self.assertFalse(guard.available([], 7180, 100))
        for now, start in ((10, 11), (11, -1), (True, 0), (10, True), (float('nan'), 9), (float('inf'), 9)):
            with self.assertRaises(ValueError):
                guard.available([], now, start)
        unknown = [r for r in self.plan if not r['size']]
        row = dict(failed(unknown[0]), http=200, status='received', same_name=True,
                   same_container=True, bytes=guard.MAX_OBJECT, sha256='c' * 64)
        self.assertTrue(guard.available([row], 110, 100))
        self.assertFalse(guard.available([row, receipt(self.plan[0])], 110, 100))
        with self.assertRaises(ValueError):
            guard.available([dict(row, bytes=guard.MAX_OBJECT + 1)], 110, 100)


class WavePinTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.out = Path(temp.name)
        self.snapshot = self.out / 'versions'
        self.selection = guard._selection()
        self.ids = list(self.selection)
        self.doc = self.selection[self.ids[0]]
        self.data = RAR + b'x' * (int(self.doc['size']) - len(RAR))
        self.row = dict(receipt(self.doc), sha256=hashlib.sha256(self.data).hexdigest())
        self.hashes = {key: hashlib.sha256(key.encode()).hexdigest()
                       for key, r in self.selection.items() if r['size']}
        self.hashes[self.ids[0]] = self.row['sha256']
        self.lines = [k + '|' + v for k, v in self.hashes.items()]
        self.write(self.lines)
        self.objects = self.out / 'objects'
        self.path = self.objects / self.row['sha256']
        clock = patch.object(guard.time, 'time', return_value=123456)
        clock.start()
        self.addCleanup(clock.stop)

    def write(self, lines):
        self.snapshot.write_text('\n'.join(lines) + '\n')

    def resume(self):
        return guard.guard(self.out, [self.row], self.snapshot, self.ids)

    def test_valid_resume_and_drift_of_unrequested_version_or_clock(self):
        self.assertEqual(guard.guard(self.out, [], self.snapshot, self.ids), (123456, self.hashes))
        self.objects.mkdir()
        self.path.write_bytes(self.data)
        self.write(reversed(self.lines))
        self.assertEqual(self.resume(), (123456, self.hashes))
        self.write([*self.lines[:-1], self.lines[-1].split('|')[0] + '|' + 'c' * 64])
        with self.assertRaises(ValueError):
            self.resume()
        self.write(self.lines)
        (self.out / 'wave-start').write_text('123455')
        with self.assertRaises(ValueError):
            self.resume()

    def test_receipt_is_checked_against_object_and_history(self):
        guard.guard(self.out, [], self.snapshot, self.ids)
        self.objects.mkdir()
        for data in (b'', self.data[:-1], self.data[:-1] + b'y', b'0' * len(self.data)):
            self.path.write_bytes(data)
            with self.assertRaises(ValueError):
                self.resume()
        self.path.unlink()
        self.path.symlink_to(self.snapshot)
        with self.assertRaises(ValueError):
            self.resume()
        self.path.unlink()
        other = self.data[:-1] + b'z'
        self.row['sha256'] = hashlib.sha256(other).hexdigest()
        (self.objects / self.row['sha256']).write_bytes(other)
        with self.assertRaises(ValueError):
            self.resume()

    def test_selection_and_unique_historical_ids_before_any_write(self):
        for ids in (self.ids[:-1], self.ids[:-1] + [self.ids[0]], self.ids[:-1] + ['0']):
            with self.assertRaises(ValueError):
                guard.guard(self.out, [], self.snapshot, ids)
        for lines in (self.lines[:-1], self.lines + [self.lines[0]], self.lines[:-1] + [self.lines[0]],
                      self.lines[:-1] + [self.lines[-1].split('|')[0] + '|' + self.row['sha256']],
                      self.lines[:-1] + ['99999999|' + 'a' * 64], self.lines[:-1] + [self.lines[-1] + '|x']):
            self.write(lines)
            with self.assertRaises(ValueError):
                guard.guard(self.out, [], self.snapshot, self.ids)
        self.assertFalse((self.out / 'wave-start').exists())
        self.write(self.lines)
        with self.assertRaises(ValueError):
            self.resume()

    def test_magic_is_format_specific(self):
        self.objects.mkdir()
        for fmt, marker in [('pdf', b'%PDF-1.7'), ('rar', RAR), ('rar', b'Rar!\x1a\x07\x00'),
                            ('7z', b"7z\xbc\xaf'\x1c"), ('zip', b'PK\x03\x04'),
                            ('doc', bytes.fromhex('d0cf11e0a1b11ae1'))]:
            self.path.write_bytes(marker)
            self.assertTrue(guard.signature(self.path, fmt))
            self.assertFalse(guard.signature(self.path, 'unknown'))
            self.path.write_bytes(marker[:3])
            self.assertFalse(guard.signature(self.path, fmt))


class RarMembersTest(unittest.TestCase):
    def entry(self, **changes):
        fields = dict(Path='public/book.XLSX', Folder='-', Size='123', CRC='123456ab', Solid='-',
                      Encrypted='-', **{'Split Before': '-', 'Split After': '-'})
        fields.update(changes)
        return '\n'.join(k + ' = ' + v for k, v in fields.items()).encode()

    def test_order_sizes_and_crcs_without_names(self):
        listing = b'\n\n'.join((self.entry(Path='folder', Folder='+', Size='0'), self.entry(),
                                self.entry(Path='second.xlsx', Size='1', CRC='FFFFFFFF')))
        self.assertEqual(rar_review.members(listing), [(123, 0x123456AB), (1, 0xFFFFFFFF)])

    def test_unsafe_or_ambiguous_listing(self):
        with self.assertRaises((KeyError, ValueError)):
            rar_review.members(b'')
        invalid = [b'\xff', self.entry() + b'\nPath = extra.xlsx', self.entry() + b'\ninvalid']
        for k in ('Encrypted', 'Split Before', 'Split After', 'Solid', 'Symbolic Link',
                  'Hard Link', 'Copy Link', 'Alternate Stream'):
            invalid.append(self.entry(**{k: '+'}))
        for name in ('../file.xlsx', 'dir\\..\\file.xlsx', '/root.xlsx', 'C:\\root.xlsx', 'doc.xlsm'):
            invalid.append(self.entry(Path=name))
        invalid.extend((self.entry(Size='0'), self.entry(Size=str(rar_review.CAP + 1)),
                        self.entry(CRC='1234'), self.entry(CRC='ZZZZZZZZ'), self.entry(Folder='+')))
        for listing in invalid:
            with self.assertRaises(ValueError):
                rar_review.members(listing)


class ReadOnlyReviewTest(unittest.TestCase):
    def test_missing_failure_or_changed_order_cannot_reopen_a_closed_sample(self):
        rows = [receipt(row) for row in list(guard._selection().values())[:3]]
        rows.append(failed(list(guard._selection().values())[3]))
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / 'candidates.csv').write_bytes(guard.CANDIDATES.read_bytes())
            for bad in (rows[:-1], rows[::-1], [*rows, rows[0]]):
                with self.assertRaisesRegex(ValueError, 'unexpected closed selection'):
                    guard.verify_closed_sources(root, bad)

    def test_existing_selection_requires_real_allocation_and_identical_members(self):
        import json
        from contextlib import redirect_stdout
        from io import StringIO
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            folder = root / 'fetched'
            folder.mkdir()
            (folder / 'objects').mkdir()
            sha = hashlib.sha256(RAR).hexdigest()
            (folder / 'objects' / sha).write_bytes(RAR)
            (folder / 'wave-start').write_text('100')
            (folder / 'selection').write_text(guard.DIGEST + ' online')
            entry = dict(id=1, status='received', bytes=len(RAR), sha256=sha,
                         same_size=True, same_sha=True, same_name=True, same_container=True)
            (folder / 'journal.jsonl').write_text(json.dumps(entry))
            allocation = folder / 'rar-allocation.json'
            inventory = dict(members=32, size=3200)
            plan = [dict(id=1, sha=sha, allowed=True, **inventory)]
            cached = folder / 'review-1.json'
            items = [dict(profiled=1, frames_complete=1, frames_verified=1, sheets=1, catalog=1,
                          sha256=hashlib.sha256(str(i).encode()).hexdigest(), bytes=100) for i in range(32)]

            def verify():
                with redirect_stdout(StringIO()):
                    rar_review.run(root, verify_existing=True)

            def state():
                return {f: (f.stat().st_mtime_ns, f.read_bytes()) for f in folder.rglob('*') if f.is_file()}

            with patch.object(guard, 'verify_closed_sources'), patch.object(guard, 'available', return_value=False), \
                    patch.object(rar_review, 'sandbox') as inspect:
                inspect.return_value = inventory
                with self.assertRaises(ValueError):
                    verify()
                self.assertFalse(allocation.exists())
                allocation.write_text(json.dumps(plan))
                with self.assertRaises(ValueError):
                    verify()
                self.assertFalse(cached.exists())
                cached.write_text(json.dumps(items))
                before = state()
                inspect.side_effect = [inventory, items[::-1]]
                with self.assertRaises(ValueError):
                    verify()
                self.assertEqual(before, state())
                inspect.side_effect = [inventory, items]
                verify()
                self.assertEqual(before, state())


if __name__ == '__main__':
    unittest.main()
