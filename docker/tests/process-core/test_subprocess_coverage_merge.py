import json
from pathlib import Path
import subprocess
import tempfile
import unittest
import xml.etree.ElementTree as ET


ROOT = Path(__file__).resolve().parents[3]
MERGER = ROOT / 'docker/scripts/merge-subprocess-coverage.php'


class SubprocessCoverageMergeTest(unittest.TestCase):
    def _make_base_php(self, path: Path, target_file: Path) -> None:
        script = r"""
require $argv[1].'/vendor/autoload.php';
$data = new SebastianBergmann\CodeCoverage\Data\ProcessedCodeCoverageData(false);
$raw = SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData::fromLineCoverage([
    $argv[3] => [181 => -1, 184 => -1, 201 => -1],
]);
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
    . "return \\unserialize(<<<'END_OF_COVERAGE_SERIALIZATION'\n"
    . serialize($serialized) . "\n"
    . "END_OF_COVERAGE_SERIALIZATION\n);";
file_put_contents($argv[2], $content);
"""
        subprocess.run(['php', '-r', script, str(ROOT), str(path), str(target_file)], check=True)

    def _run_merger(self, *args: str) -> subprocess.CompletedProcess[str]:
        return subprocess.run(
            ['php', str(MERGER), *args],
            capture_output=True,
            text=True,
            cwd=ROOT,
        )

    def test_merges_subprocess_hits_without_double_counting_and_leaves_control_uncovered(self):
        target = (ROOT / 'app/Services/Procurement/Prepare/Archive/ZipArchiveAdapter.php').resolve()
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            base_php = root / 'base.php'
            sub_dir = root / 'sub'
            sub_dir.mkdir()
            self._make_base_php(base_php, target)

            for idx, lines in enumerate(({str(181): 1, str(201): -1}, {str(181): 1, str(184): 1, str(201): -1})):
                (sub_dir / f'run-{idx}.json').write_text(json.dumps({
                    'format': 'agelto-subprocess-coverage/v1',
                    'run_id': 'run-1',
                    'shard': 'coverage-1',
                    'sha': 'a' * 40,
                    'test_id': 'c' * 64,
                    'pid': 100 + idx,
                    'files': {str(target): lines},
                }))

            out_php = root / 'merged.php'
            out_clover = root / 'clover.xml'
            res = self._run_merger(
                '--base-php', str(base_php),
                '--subproc-dir', str(sub_dir),
                '--run-id', 'run-1',
                '--shard', 'coverage-1',
                '--sha', 'a' * 40,
                '--app-root', str(ROOT),
                '--out-php', str(out_php),
                '--out-clover', str(out_clover),
            )
            self.assertEqual(res.returncode, 0, res.stderr)
            self.assertTrue(out_php.is_file())
            roundtrip = root / 'roundtrip.xml'
            subprocess.run(['php', '-r', r"""
require $argv[1].'/vendor/autoload.php';
$merged = (new SebastianBergmann\CodeCoverage\Serialization\Merger)->merge([$argv[2], $argv[2]]);
SebastianBergmann\CodeCoverage\Report\Facade::fromSerializedData($merged)->renderClover($argv[3]);
""", str(ROOT), str(out_php), str(roundtrip)], check=True)
            self.assertEqual([n.attrib for n in ET.parse(roundtrip).findall('.//file/line')],
                             [n.attrib for n in ET.parse(out_clover).findall('.//file/line')])

            xml = ET.parse(out_clover).getroot()
            counts = {
                int(line.attrib['num']): int(line.attrib['count'])
                for line in xml.findall('.//file/line')
            }
            self.assertEqual(counts.get(181), 1)
            self.assertEqual(counts.get(184), 1)
            self.assertEqual(counts.get(201), 0)

    def test_rejects_foreign_run_id_corrupt_json_wrong_sha_and_outside_path(self):
        target = (ROOT / 'app/Services/Procurement/Prepare/Archive/ZipArchiveAdapter.php').resolve()
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            base_php = root / 'base.php'
            self._make_base_php(base_php, target)

            cases = {
                'corrupt': '{broken',
                'wrong_run': json.dumps({
                    'format': 'agelto-subprocess-coverage/v1',
                    'run_id': 'other',
                    'shard': 'coverage-1',
                    'sha': 'a' * 40,
                    'test_id': 'c' * 64,
                    'pid': 1,
                    'files': {},
                }),
                'wrong_sha': json.dumps({
                    'format': 'agelto-subprocess-coverage/v1',
                    'run_id': 'run-1',
                    'shard': 'coverage-1',
                    'sha': 'b' * 40,
                    'test_id': 'c' * 64,
                    'pid': 1,
                    'files': {},
                }),
                'outside_path': json.dumps({
                    'format': 'agelto-subprocess-coverage/v1',
                    'run_id': 'run-1',
                    'shard': 'coverage-1',
                    'sha': 'a' * 40,
                    'test_id': 'c' * 64,
                    'pid': 1,
                    'files': {'/etc/passwd': {'1': 1}},
                }),
            }
            sample = json.loads(cases['wrong_sha'])
            sample['sha'] = 'a' * 40
            cases['wrong_shard'] = json.dumps(dict(sample, shard='coverage-2'))
            cases['invalid_line'] = json.dumps(dict(sample, files={str(target): {'181x': 1}}))
            cases['oversized'] = json.dumps(sample) + ' ' * 8_388_608
            for name, content in cases.items():
                with self.subTest(case=name):
                    sub_dir = root / f'sub-{name}'
                    sub_dir.mkdir()
                    (sub_dir / 'bad.json').write_text(content)
                    res = self._run_merger(
                        '--base-php', str(base_php),
                        '--subproc-dir', str(sub_dir),
                        '--run-id', 'run-1',
                        '--shard', 'coverage-1',
                        '--sha', 'a' * 40,
                        '--app-root', str(ROOT),
                        '--out-clover', str(root / f'{name}.xml'),
                    )
                    self.assertNotEqual(res.returncode, 0)


if __name__ == '__main__':
    unittest.main()
