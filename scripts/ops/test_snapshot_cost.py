"""Offline status and accounting tests. No Docker or database access."""
from pathlib import Path
import runpy
import subprocess
import unittest
from unittest.mock import patch

import snapshot_cost

score = runpy.run_path(str(Path(__file__).with_name('compare-synthesis.py')))


class ReplayProofTest(unittest.TestCase):
    def setUp(self):
        self.row = dict(code='demo', restored=False, private_bytes=True, analysis_digest='b'*64,
                        positions=0, analysis_same=True, batches_same=True)
        self.replay = dict(restored=False, private_bytes=True, analysis_digest='b'*64, positions=0)

    def test_empty_analysis_is_never_a_positive_extraction(self):
        self.row.update(verified=True, db_read=True, detected='txt', gaps=[])
        self.replay.update(db_read=True, elapsed_ms=0)
        score['compare']({}, {'demo': self.row}, {'demo': self.replay}, {'demo': 'tune'})
        self.assertTrue(self.row['private_digest_same'])
        self.assertFalse(self.row['private_nonempty'])
        self.assertIsNone(self.row['restore_digest_same'])

    def test_both_missing_or_malformed_digests_are_not_proof(self):
        for value in (None, '', 'abc', 'z'*64):
            with self.subTest(value=value), self.assertRaises(ValueError):
                score['verified_replay'](dict(self.row, analysis_digest=value), dict(self.replay, analysis_digest=value))

    def test_unavailable_both_times(self):
        self.assertFalse(score['verified_replay'](dict(self.row, private_bytes=False),
                                                  dict(self.replay, private_bytes=False)))

    def test_changed_source_count_or_payload(self):
        for change in (dict(restored=True), dict(private_bytes=1), dict(private_bytes=False),
                       dict(analysis_digest='c'*64), dict(positions=1)):
            with self.subTest(change=change), self.assertRaises(ValueError):
                score['verified_replay'](self.row, self.replay | change)
        with self.assertRaises(ValueError):
            score['verified_replay'](dict(self.row, batches_same=False), self.replay)


class AccountingTest(unittest.TestCase):
    def test_reject_outside_fixture(self):
        with patch.object(subprocess, 'run') as command:
            for container, database in [('f'*64, 'production'), ('x', 'intel_synthesis_source')]:
                with self.assertRaises(ValueError):
                    snapshot_cost.measure(container, database)
            self.assertIsNone(snapshot_cost.sample('bad'))
            command.assert_not_called()

    def test_separate_inode_and_byte_samples(self):
        with patch.object(subprocess, 'run') as command:
            command.return_value = subprocess.CompletedProcess([], 0, stdout=b'4096 256 254 512 509\n')
            self.assertEqual((8192, 3), snapshot_cost.sample('f'*64))
            command.return_value = subprocess.CompletedProcess([], 1)
            self.assertIsNone(snapshot_cost.sample('f'*64))
