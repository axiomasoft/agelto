import importlib.util
import json
from datetime import datetime, timezone
from pathlib import Path
import tempfile
import unittest


MODULE_PATH = Path(__file__).resolve().parents[2] / 'scripts/pest-shard-timings.py'
SPEC = importlib.util.spec_from_file_location('pest_shard_timings', MODULE_PATH)
timings = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(timings)


def junit(directory: Path, name: str, cases: list[tuple[str, str]]) -> Path:
    path = directory / name
    body = ''.join(f'<testcase classname="{cls}" name="case" time="{seconds}"/>' for cls, seconds in cases)
    path.write_text(f'<testsuites><testsuite>{body}</testsuite></testsuites>')
    return path


class PestShardTimingsTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.directory = Path(self.temp.name)

    def test_junit_class_names_become_the_names_pest_lists(self):
        report = junit(self.directory, 'one.xml', [('Tests.Feature.FooTest', '1.5'), ('P.Tests.Unit.BarTest', '2')])
        self.assertEqual(timings.class_timings([report]), {'Tests\\Feature\\FooTest': 1.5, 'Tests\\Unit\\BarTest': 2.0})

    def test_cases_of_one_class_add_up_and_the_slowest_report_wins(self):
        first = junit(self.directory, 'a.xml', [('Tests.FooTest', '1'), ('Tests.FooTest', '2')])
        second = junit(self.directory, 'b.xml', [('Tests.FooTest', '2.5'), ('Tests.BarTest', '1')])
        self.assertEqual(timings.class_timings([first, second]), {'Tests\\BarTest': 1.0, 'Tests\\FooTest': 3.0})

    def test_routine_requires_every_class_once_and_excludes_load(self):
        for file in ('Feature/FooTest.php', 'Unit/BarTest.php', 'Integration/Procurement/Load/LoadTest.php'):
            path = self.directory / file
            path.parent.mkdir(parents=True, exist_ok=True)
            path.touch()
        feature = junit(self.directory, 'feature.xml', [('P.Tests.Feature.FooTest', '1')])
        unit = junit(self.directory, 'unit.xml', [('Tests.Unit.BarTest', '1')])
        with self.assertRaisesRegex(ValueError, 'more than one'):
            timings.class_timings([feature, feature], verify_routine=True)
        with self.assertRaisesRegex(ValueError, 'BarTest'):
            timings.verify_classes(timings.class_timings([feature]), self.directory)
        timings.verify_classes(timings.class_timings([feature, unit], verify_routine=True), self.directory)

    def test_a_case_without_a_class_or_an_empty_report_is_an_error(self):
        nameless = self.directory / 'nameless.xml'
        nameless.write_text('<testsuites><testcase name="x" time="1"/></testsuites>')
        with self.assertRaisesRegex(ValueError, 'without a class name'):
            timings.class_timings([nameless])
        empty = self.directory / 'empty.xml'
        empty.write_text('<testsuites/>')
        with self.assertRaisesRegex(ValueError, 'no test cases'):
            timings.class_timings([empty])

    def test_prepare_prefers_cache_and_reconciles_the_current_class_set(self):
        cache = self.directory / 'cached.json'
        output = self.directory / 'shards.json'
        (self.directory / 'Unit').mkdir()
        for test in ('Known', 'New'):
            (self.directory / 'Unit' / f'{test}Test.php').touch()
        known = 'Tests\\Unit\\KnownTest'
        new = 'Tests\\Unit\\NewTest'
        fallback = self.directory / '.pest/routine.json'
        fallback.parent.mkdir()
        output.write_text(timings.shards_file({known: 99.0}, datetime.now(timezone.utc)))
        with self.assertRaises(FileNotFoundError):
            timings.prepare(cache, output, self.directory)
        for source, value in ((fallback, 1.0), (cache, 3.0)):
            source.write_text(timings.shards_file({known: value, 'Removed': 5.0}, datetime.now(timezone.utc)))
            timings.prepare(cache, output, self.directory)
            self.assertEqual(json.loads(output.read_text())['timings'], {known: value, new: (value + 5.0) / 2})

    def test_green_weights_use_three_distinct_runs_and_keep_class_coverage(self):
        (self.directory / 'Unit').mkdir()
        (self.directory / 'Unit/SlowTest.php').touch()
        current = self.directory / 'current.json'
        output = self.directory / 'cache/shards.json'
        name = 'Tests\\Unit\\SlowTest'
        for run, weight, expected in [('1', 42, 42), ('1', 1, 1), ('2', 3, 3), ('3', 99, 3), ('4', 5, 5)]:
            current.write_text(timings.shards_file({name: weight}, datetime.now(timezone.utc)))
            timings.record_green(current, output, run, self.directory)
            self.assertEqual(json.loads(output.read_text())['timings'], {name: expected})
        (self.directory / 'Unit/MissingTest.php').touch()
        with self.assertRaisesRegex(ValueError, 'routine class mismatch'):
            timings.record_green(current, output, '5', self.directory)

    def test_the_file_has_the_layout_pest_reads(self):
        content = json.loads(timings.shards_file({'Tests\\B': 1.0, 'Tests\\A': 2.0},
                                                 datetime(2026, 12, 8, tzinfo=timezone.utc)))
        self.assertEqual(content['timings'], {'Tests\\B': 1.0, 'Tests\\A': 2.0})
        self.assertRegex(content['checksum'], r'^[0-9a-f]{32}$')
        self.assertEqual(content['updated_at'], '2026-12-08T00:00:00+00:00')


if __name__ == '__main__':
    unittest.main()
