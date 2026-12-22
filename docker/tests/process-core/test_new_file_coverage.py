import importlib.util
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[3]
sys.path.insert(0, str(ROOT / 'docker/scripts/ci'))
import plan

SPEC = importlib.util.spec_from_file_location('check_new_file_coverage', ROOT / 'docker/scripts/check-new-file-coverage.py')
checker = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(checker)


class NewFileCoverageTest(unittest.TestCase):
    def _write_clover(self, path: Path, files: list[tuple[str, int, int]]) -> Path:
        nodes = ''.join(
            f'<file name="{name}"><metrics statements="{stmts}" coveredstatements="{cov}"/></file>'
            for name, stmts, cov in files
        )
        clover = path / 'clover.xml'
        clover.write_text(f'<coverage><project>{nodes}<metrics statements="100" coveredstatements="95"/></project></coverage>')
        return clover

    def _write_provenance(self, path: Path, sha: str) -> Path:
        prov = path / 'provenance-coverage.json'
        prov.write_text(json.dumps({'candidate': sha}))
        return prov

    def test_classifies_covered_uncovered_declaration_only_and_missing(self):
        sha = 'a' * 40
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            prov = self._write_provenance(root, sha)
            clover = self._write_clover(root, [
                ('/var/www/html/app/CoveredService.php', 10, 1),
                ('/var/www/html/app/Services/UncoveredService.php', 5, 0),
                ('/var/www/html/app/Contracts/PureInterface.php', 0, 0),
            ])
            ok, rows, note = checker.evaluate(
                clover,
                [
                    'app/CoveredService.php',
                    'app/Services/UncoveredService.php',
                    'app/Contracts/PureInterface.php',
                    'app/MissingFromReport.php',
                ],
                sha,
                prov,
            )
            self.assertFalse(ok)
            self.assertEqual(note, '')
            by_path = {row['path']: row['status'] for row in rows}
            self.assertEqual(by_path, {
                'app/CoveredService.php': 'covered',
                'app/Services/UncoveredService.php': 'uncovered',
                'app/Contracts/PureInterface.php': 'no_executable_statements',
                'app/MissingFromReport.php': 'missing_from_report',
            })

    def test_passes_with_reason_when_empty_and_fails_on_bad_sha_missing_report_or_missing_base(self):
        sha = 'a' * 40
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            prov = self._write_provenance(root, sha)
            clover = self._write_clover(root, [('/var/www/html/app/New.php', 4, 4)])

            ok, rows, note = checker.evaluate(clover, [], sha, prov)
            self.assertTrue(ok)
            self.assertEqual(rows, [])
            self.assertIn('No new app/**/*.php files', note)

            ok, _, note = checker.evaluate(clover, ['app/New.php'], 'b' * 40, prov)
            self.assertFalse(ok)
            self.assertIn('SHA mismatch', note)

            ok, _, note = checker.evaluate(root / 'absent.xml', ['app/New.php'], sha, prov)
            self.assertFalse(ok)
            self.assertIn('Clover coverage report missing', note)

            ok, _, note = checker.evaluate(clover, [], sha, prov, base_missing=True)
            self.assertFalse(ok)
            self.assertIn('base SHA is unavailable', note)

    def test_git_diff_handles_add_root_nested_copy_pure_rename_and_delete(self):
        with tempfile.TemporaryDirectory() as tmp:
            repo = Path(tmp)
            subprocess.run(['git', 'init', '-q'], cwd=repo, check=True)
            subprocess.run(['git', 'config', 'user.email', 'test@example.test'], cwd=repo, check=True)
            subprocess.run(['git', 'config', 'user.name', 'Test'], cwd=repo, check=True)
            (repo / 'app/Sub').mkdir(parents=True)
            (repo / 'app/ToRename.php').write_text("<?php\n// exact content line 1\n// exact content line 2\n")
            (repo / 'app/ToCopy.php').write_text("<?php\n// copied line 1\n// copied line 2\n")
            (repo / 'app/Edited.php').write_text(''.join(f'// unique line {i:02}\n' for i in range(20)))
            (repo / 'app/ToDelete.php').write_text("<?php\n// deleted legacy class\n")
            subprocess.run(['git', 'add', '.'], cwd=repo, check=True)
            subprocess.run(['git', 'commit', '-q', '-m', 'base'], cwd=repo, check=True)
            base_sha = subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=repo, text=True).strip()

            (repo / 'app/RootNew.php').write_text("<?php\n// root new service\n")
            (repo / 'app/Sub/NestedNew.php').write_text("<?php\n// nested new service\n")
            (repo / 'app/ToRename.php').rename(repo / 'app/RenamedExact.php')
            (repo / 'app/CopiedNew.php').write_text((repo / 'app/ToCopy.php').read_text())
            (repo / 'app/ToDelete.php').unlink()
            (repo / 'app/ToCopy.php').write_text('<?php // new contents')
            (repo / 'app/Sub/Edited copy.php').write_text((repo / 'app/Edited.php').read_text().replace('19', '99'))
            (repo / 'app/Edited.php').unlink()
            subprocess.run(['git', 'add', '-A'], cwd=repo, check=True)
            subprocess.run(['git', 'commit', '-q', '-m', 'head'], cwd=repo, check=True)

            detected = plan.new_app_php_files(base_sha, cwd=repo)
            self.assertEqual(detected, ['app/CopiedNew.php', 'app/RootNew.php', 'app/Sub/Edited copy.php', 'app/Sub/NestedNew.php'])
            self.assertIsNone(plan.new_app_php_files('f' * 40, cwd=repo))
            self.assertIsNone(plan.new_app_php_files('0' * 40, cwd=repo))

    def test_real_gate_checks_plan_and_both_new_file_outputs(self):
        for event in ('pull_request', 'merge_group', 'push'):
            for mode in ('fast', 'gate'):
                files = ['app/New File.php']
                jobs = plan.route(event, '', set(files), files)['jobs']
                results = {job: {'result': 'success', 'outputs': {'digest': 'a' * 64, 'attempt': '1'}} for job in jobs}
                def verdict(raw, available='true', required=jobs):
                    env = dict(os.environ, GITHUB_EVENT_NAME=event, GITHUB_RUN_ATTEMPT='1', GITHUB_STEP_SUMMARY='',
                               RESULTS=json.dumps(results), REQUIRED=json.dumps(required),
                               NEW_PHP_FILES=raw, NEW_PHP_FILES_BASE_AVAILABLE=available)
                    return subprocess.run([sys.executable, '-B', str(Path(plan.__file__)), mode],
                                          env=env, capture_output=True, text=True)
                valid = verdict(json.dumps(files))
                self.assertEqual(valid.returncode, 0, valid.stderr)
                for bad in ('', '{', '{}', 'null', '[1]'):
                    self.assertNotEqual(verdict(bad).returncode, 0)
                if event != 'push':
                    self.assertNotEqual(verdict('[]', 'false').returncode, 0)
                    self.assertNotEqual(verdict(json.dumps(files), required=[x for x in jobs if x != 'coverage-merge']).returncode, 0)

    def test_accepts_new_file_executed_only_in_subprocess_after_merge(self):
        sha = 'a' * 40
        target = (ROOT / 'app/Services/Procurement/Prepare/Archive/ZipArchiveAdapter.php').resolve()
        rel_target = 'app/Services/Procurement/Prepare/Archive/ZipArchiveAdapter.php'
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            base_php = root / 'base.php'
            sub_dir = root / 'sub'
            sub_dir.mkdir()
            prov = self._write_provenance(root, sha)
            make_base = r"""
require $argv[1].'/vendor/autoload.php';
$data = new SebastianBergmann\CodeCoverage\Data\ProcessedCodeCoverageData(false);
$raw = SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData::fromLineCoverage([$argv[3] => [181 => -1, 184 => -1]]);
$data->initializeUnseenData($raw);
$serialized = [
    'buildInformation' => [
        'timestamp' => 'Tue Dec 22 00:00:00 UTC 2026',
        'runtime' => ['name' => 'PHP', 'version' => PHP_VERSION, 'vendorUrl' => 'https://php.net/'],
        'phpCodeCoverage' => [
            'version' => SebastianBergmann\CodeCoverage\Version::id(),
            'serializationFormat' => SebastianBergmann\CodeCoverage\Serialization\Serializer::SERIALIZATION_FORMAT,
            'driverInformation' => ['name' => 'PCOV', 'version' => '1.0'],
        ],
    ],
    'basePath' => '',
    'codeCoverage' => $data,
    'testResults' => [],
];
$content = '<?php // phpunit/php-code-coverage serialization format ' . SebastianBergmann\CodeCoverage\Serialization\Serializer::SERIALIZATION_FORMAT . "\n"
    . "return \\unserialize(<<<'END_OF_COVERAGE_SERIALIZATION'\n" . serialize($serialized) . "\nEND_OF_COVERAGE_SERIALIZATION\n);";
file_put_contents($argv[2], $content);
"""
            subprocess.run(['php', '-r', make_base, str(ROOT), str(base_php), str(target)], check=True)
            (sub_dir / 'child.json').write_text(json.dumps({
                'format': 'agelto-subprocess-coverage/v1',
                'run_id': 'run-1',
                'shard': 'coverage-1',
                'sha': sha,
                'test_id': 'c' * 64,
                'pid': 42,
                'files': {str(target): {'181': 1, '184': -1}},
            }))
            merged_clover = root / 'merged.xml'
            subprocess.run([
                'php', str(ROOT / 'docker/scripts/merge-subprocess-coverage.php'),
                '--base-php', str(base_php),
                '--subproc-dir', str(sub_dir),
                '--run-id', 'run-1',
                '--shard', 'coverage-1',
                '--sha', sha,
                '--app-root', str(ROOT),
                '--out-clover', str(merged_clover),
            ], check=True, capture_output=True)
            ok, rows, _ = checker.evaluate(merged_clover, [rel_target], sha, prov, app_root=str(ROOT))
            self.assertTrue(ok)
            self.assertEqual(rows[0]['status'], 'covered')
            self.assertEqual(rows[0]['covered'], 1)


if __name__ == '__main__':
    unittest.main()
