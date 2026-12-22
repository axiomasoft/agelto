from collections import Counter
import importlib.util
from pathlib import Path
import tempfile
import unittest


PATH = Path(__file__).resolve().parents[2] / 'scripts/ci/coverage_balance.py'
SPEC = importlib.util.spec_from_file_location('coverage_balance', PATH)
balance = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(balance)


class CoverageBalanceTest(unittest.TestCase):
    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.root = Path(folder.name)
        self.rows = [f'<testcase classname="T{i}" name="case" time="{i}"/>' for i in range(1, 5)]
        for i, row in enumerate(self.rows, 1):
            (self.root / f'coverage-{i}.xml').write_text(f'<testsuite>{row * 2}</testsuite>')

    def test_partition_is_reproducible_without_cache_or_after_class_changes(self):
        classes = ['B', 'D', 'A', 'F', 'C', 'E']
        for weights in ({}, {'A': 1, 'B': 8, 'removed': 5}):
            bins = balance.partition(classes, weights)
            self.assertEqual(bins, balance.partition(reversed(classes), weights))
            self.assertEqual(Counter(sum(bins, [])), Counter(classes))
        self.assertEqual(bins[0], ['B'])
        self.assertEqual(bins[1], ['C', 'F'])

    def test_dataset_multiplicity_and_sum_are_preserved(self):
        serial = self.root / 'serial.xml'
        serial.write_text('<testsuite>' + ''.join(self.rows * 2) + '</testsuite>')
        result = balance.simulate(self.root, serial=serial)
        self.assertEqual(result['tests'], 8)
        self.assertEqual(sum(result['model_seconds']), result['junit_sum'])
        serial.write_text('<testsuite>' + ''.join(self.rows) + '</testsuite>')
        with self.assertRaisesRegex(ValueError, 'multiplicities'):
            balance.simulate(self.root, serial=serial)

    def test_reject_incomplete_failed_or_duplicate_input(self):
        path = self.root / 'coverage-4.xml'
        for row in (self.rows[0], self.rows[3].replace('4"/>', 'nan"/>'),
                    self.rows[3].replace('/>', '><error/></testcase>')):
            path.write_text(f'<testsuite>{row}</testsuite>')
            with self.assertRaises(ValueError):
                balance.simulate(self.root)
        path.rename(self.root / 'junit-routine.xml')
        with self.assertRaisesRegex(ValueError, 'exactly one'):
            balance.simulate(self.root)
