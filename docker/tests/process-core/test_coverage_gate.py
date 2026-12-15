import importlib.util
from pathlib import Path
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[3]
SPEC = importlib.util.spec_from_file_location('coverage_gate', ROOT / 'docker/scripts/coverage-gate.py')
gate = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(gate)


class CoverageGateTest(unittest.TestCase):
    def _write_clover(self, path: Path, files: list[tuple[str, int, int]], total: int = 100, covered: int = 90) -> Path:
        file_nodes = ''.join(
            f'<file name="{name}"><metrics statements="{stmts}" coveredstatements="{cov}"/></file>'
            for name, stmts, cov in files
        )
        clover = path / 'clover.xml'
        clover.write_text(
            f'<coverage><project>{file_nodes}'
            f'<metrics statements="{total}" coveredstatements="{covered}"/></project></coverage>',
            encoding='utf-8',
        )
        return clover

    def test_passes_when_global_and_all_critical_files_meet_floor(self):
        with tempfile.TemporaryDirectory() as temp:
            clover = self._write_clover(
                Path(temp),
                [('/var/www/html/app/A.php', 10, 6), ('/var/www/html/app/B.php', 20, 12)],
            )
            result = gate.check_coverage(clover, 85.8, 55.0, ['app/A.php', 'app/B.php'])
            self.assertIn('critical files=2', result)

    def test_duplicate_critical_entries_in_clover_cannot_mask_missing_file(self):
        with tempfile.TemporaryDirectory() as temp:
            clover = self._write_clover(
                Path(temp),
                [('/var/www/html/app/A.php', 10, 8), ('/var/www/html/app/A.php', 10, 8)],
            )
            with self.assertRaises(SystemExit) as ctx:
                gate.check_coverage(clover, 85.8, 55.0, ['app/A.php', 'app/Missing.php'])
            self.assertIn('app/Missing.php', str(ctx.exception))

    def test_fails_when_global_or_critical_coverage_below_threshold(self):
        with tempfile.TemporaryDirectory() as temp:
            clover = self._write_clover(Path(temp), [('/var/www/html/app/A.php', 10, 5)], total=100, covered=90)
            with self.assertRaises(SystemExit) as ctx:
                gate.check_coverage(clover, 85.8, 55.0, ['app/A.php'])
            self.assertIn('app/A.php=50.00%', str(ctx.exception))

            clover_low_global = self._write_clover(Path(temp), [('/var/www/html/app/A.php', 10, 8)], total=100, covered=80)
            with self.assertRaises(SystemExit) as ctx:
                gate.check_coverage(clover_low_global, 85.8, 55.0, ['app/A.php'])
            self.assertIn('Global statement coverage', str(ctx.exception))


if __name__ == '__main__':
    unittest.main()
