"""TIA mode records Pest tests only; one PHPUnit class aborts the whole baseline recording."""
from pathlib import Path
import re
import unittest

ROOT = Path(__file__).resolve().parents[3]
SUITES = ("tests/Unit", "tests/Feature", "tests/Integration")
PHPUNIT_CLASS = re.compile(r"^\s*(?:final\s+|abstract\s+)?class\s+\w+\s+extends\s+\S*TestCase\b", re.M)


class PestOnlySuitesTest(unittest.TestCase):
    def test_suites_contain_no_phpunit_test_classes(self):
        offenders = sorted(str(path.relative_to(ROOT)) for suite in SUITES
                           for path in (ROOT / suite).rglob("*Test.php")
                           if PHPUNIT_CLASS.search(path.read_text(encoding="utf-8")))
        self.assertEqual(offenders, [], "convert these PHPUnit classes to Pest tests")

    def test_guard_recognises_a_phpunit_class(self):
        self.assertIsNotNone(PHPUNIT_CLASS.search("final class FooTest extends TestCase\n{"))
        self.assertIsNone(PHPUNIT_CLASS.search("test('foo', function (): void {});"))


if __name__ == "__main__":
    unittest.main()
