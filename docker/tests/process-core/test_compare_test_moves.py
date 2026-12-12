from pathlib import Path
from tempfile import TemporaryDirectory
import unittest
import xml.etree.ElementTree as ET

from compare_test_moves import compare


class TestMoves(unittest.TestCase):
    def setUp(self):
        temp = TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.old = Path(temp.name) / "before.xml"
        self.new = Path(temp.name) / "after.xml"
        self.moves = [{"old": "tests/Feature/A/Test.php", "new": "tests/Feature/B/Test.php"}]
        self.report(self.old, "A")
        self.report(self.new, "B")

    def report(self, path, domain, name="пример with data set 1", assertions="2", status=None):
        root = ET.Element("testsuite")
        case = ET.SubElement(root, "testcase", file=f"/app/tests/Feature/{domain}/Test.php::{name}",
                             classname=f"Tests.Feature.{domain}.Test", name=name, assertions=assertions)
        if status:
            ET.SubElement(case, status)
        ET.ElementTree(root).write(path)

    def test_only_path_and_generated_class_change(self):
        self.assertEqual(compare([self.old], [self.new], self.moves), {"files": 1, "cases": 1, "assertions": 2})

    def test_rejects_changed_evidence(self):
        for args in ({"name": "пример with data set 2"}, {"assertions": "1"}, {"assertions": ""},
                     {"status": "skipped"}, {"status": "failure"}, {"status": "error"}):
            self.report(self.new, "B", **args)
            with self.subTest(args=args), self.assertRaises(ValueError):
                compare([self.old], [self.new], self.moves)

    def test_rejects_partial_duplicate_or_stale_reports(self):
        for after in ([], [self.new, self.new], [self.old, self.new]):
            with self.subTest(after=after), self.assertRaises(ValueError):
                compare([self.old], after, self.moves)
