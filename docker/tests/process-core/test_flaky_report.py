import importlib.util
import io
import json
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch
import zipfile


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

    def test_битый_junit_xml_сообщает_имя_файла(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            folder = root / '1' / '20261211T000000Z-1'
            folder.mkdir(parents=True)
            bad_xml = folder / 'junit.xml'
            bad_xml.write_text('<testsuites><broken>')
            (root / '1' / 'meta.json').write_text(json.dumps({
                'artifact_id': 1, 'name': 'junit-shard-1', 'run_id': 10,
                'head_sha': 'a' * 40, 'head_branch': 'main', 'created_at': '2026-12-11T00:00:00Z',
            }))
            with self.assertRaisesRegex(ValueError, str(bad_xml)):
                flaky.analyze(root)

    def test_collect_пагинирует_артефакты_и_ограничивает_общий_размер_распаковки(self):
        def make_zip(entries):
            buf = io.BytesIO()
            with zipfile.ZipFile(buf, 'w', compression=zipfile.ZIP_DEFLATED) as zf:
                for name, data in entries:
                    zf.writestr(name, data)
            return buf.getvalue()

        small_zip = make_zip([('junit.xml', junit(('ok', '')))])
        page1 = [{'id': i, 'name': 'other-artifact', 'expired': False,
                  'archive_download_url': f'https://api.github.com/a/{i}', 'created_at': '2026-12-11T00:00:00Z'}
                 for i in range(1, 101)]
        page2 = [{'id': 101, 'name': 'junit-shard-1', 'expired': False,
                  'archive_download_url': 'https://api.github.com/a/101', 'created_at': '2026-12-11T00:00:00Z'}]

        def fake_get_json(path, _token):
            if '/workflows/' in path:
                return {'workflow_runs': [{'id': 500, 'run_attempt': 1, 'head_sha': 'a' * 40, 'head_branch': 'main'}]}
            if '&page=1' in path:
                return {'total_count': 101, 'artifacts': page1}
            if '&page=2' in path:
                return {'total_count': 101, 'artifacts': page2}
            raise AssertionError(f'unexpected api path: {path}')

        class FakeResponse(io.BytesIO):
            def __enter__(self):
                return self

            def __exit__(self, *args):
                self.close()

        with tempfile.TemporaryDirectory() as temp:
            out = Path(temp)
            with patch.object(flaky, 'get_json', side_effect=fake_get_json), \
                 patch.object(flaky.urllib.request, 'urlopen', return_value=FakeResponse(small_zip)):
                stored = flaky.collect('axiomasoft/agelto', 'ci.yml', None, 1, ('junit-shard-',), out, 'tok')
            self.assertEqual(stored, 1)
            self.assertTrue((out / '101' / 'junit.xml').is_file())

        # Multi-entry zip exceeding MAX_TOTAL_EXTRACTED_BYTES must fail even if each member is under MAX_MEMBER_BYTES.
        bomb_zip = make_zip([('junit-1.xml', b'a' * 20), ('junit-2.xml', b'b' * 20)])
        with tempfile.TemporaryDirectory() as temp:
            out = Path(temp)
            with patch.object(flaky, 'MAX_MEMBER_BYTES', 30), \
                 patch.object(flaky, 'MAX_TOTAL_EXTRACTED_BYTES', 35), \
                 patch.object(flaky, 'get_json', side_effect=fake_get_json), \
                 patch.object(flaky.urllib.request, 'urlopen', return_value=FakeResponse(bomb_zip)):
                with self.assertRaisesRegex(ValueError, 'total extracted JUnit size'):
                    flaky.collect('axiomasoft/agelto', 'ci.yml', None, 1, ('junit-shard-',), out, 'tok')
            self.assertFalse((out / '101').exists())


if __name__ == '__main__':
    unittest.main()
