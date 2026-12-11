import importlib.util
import json
from pathlib import Path
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[3]
SPEC = importlib.util.spec_from_file_location('flaky_report', ROOT / 'docker/scripts/flaky-report.py')
flaky = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(flaky)


def junit(*cases):
    body = ''.join(
        f'<testcase name="{name}" classname="C" file="tests/ATest.php::{name}">{inner}</testcase>'
        for name, inner in cases)
    return f'<testsuites><testsuite name="">{body}</testsuite></testsuites>'


def artifact(root, artifact_id, run_id, sha, *cases):
    folder = root / str(artifact_id) / '20261211T000000Z-1'
    folder.mkdir(parents=True)
    (folder / 'junit.xml').write_text(junit(*cases))
    (root / str(artifact_id) / 'meta.json').write_text(json.dumps(
        {'artifact_id': artifact_id, 'name': f'junit-shard-1-{sha}', 'run_id': run_id, 'run_attempt': 1,
         'head_sha': sha, 'head_branch': 'main', 'created_at': '2026-12-11T00:00:00Z'}))


class FlakyReportTest(unittest.TestCase):
    def test_разный_исход_на_одном_коммите_это_flaky_а_на_разных_только_unstable(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            failure = '<failure>boom</failure>'
            # Same commit, re-run: one attempt failed, the other passed.
            artifact(root, 1, 10, 'a' * 40, ('flaky', failure), ('stable', ''), ('skipped', '<skipped/>'))
            artifact(root, 2, 10, 'a' * 40, ('flaky', ''), ('stable', ''), ('skipped', '<skipped/>'))
            # Another commit: a test that failed there and passed on the first one.
            artifact(root, 3, 11, 'b' * 40, ('flaky', ''), ('stable', '<error>changed code</error>'))
            report = flaky.analyze(root)

        self.assertEqual(report['artifacts'], 3)
        self.assertEqual(report['commits'], 2)
        self.assertEqual(report['runs'], 2)
        self.assertEqual([item['test'] for item in report['flaky']], ['tests/ATest.php::flaky'])
        self.assertEqual(report['flaky'][0]['failed_artifacts'], [1])
        self.assertEqual([item['test'] for item in report['unstable']], ['tests/ATest.php::stable'])
        text = flaky.markdown(report)
        self.assertIn('Flaky: passed and failed on the same commit (1)', text)
        self.assertIn('`tests/ATest.php::flaky` — commits aaaaaaa', text)

    def test_пустой_каталог_это_ошибка_а_не_чистый_отчёт(self):
        with tempfile.TemporaryDirectory() as temp:
            self.assertEqual(flaky.main(['analyze', temp]), 1)


if __name__ == '__main__':
    unittest.main()
