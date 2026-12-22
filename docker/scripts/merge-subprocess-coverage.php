<?php

declare(strict_types=1);

use SebastianBergmann\CodeCoverage\Data\ProcessedCodeCoverageData;
use SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData;
use SebastianBergmann\CodeCoverage\Report\Facade;
use SebastianBergmann\CodeCoverage\Serialization\Serializer;
use SebastianBergmann\CodeCoverage\Serialization\Unserializer;
use SebastianBergmann\CodeCoverage\Util\PathReducer;

$root = dirname(__DIR__, 2);
require_once $root.'/vendor/autoload.php';

/**
 * @param  list<string>  $argv
 * @return array<string, string>
 */
function parseOptions(array $argv): array
{
    $options = [];
    for ($i = 1, $count = count($argv); $i < $count; $i++) {
        $arg = $argv[$i];
        if (! str_starts_with($arg, '--')) {
            fwrite(STDERR, "Unexpected argument: {$arg}\n");
            exit(64);
        }
        $key = substr($arg, 2);
        if (str_contains($key, '=')) {
            [$name, $value] = explode('=', $key, 2);
            $options[$name] = $value;
        } elseif ($i + 1 < $count) {
            $options[$key] = $argv[++$i];
        } else {
            fwrite(STDERR, "Missing value for --{$key}\n");
            exit(64);
        }
    }

    return $options;
}

/**
 * Fail-closed merge of subprocess PCOV JSON payloads into serialized PHP coverage / Clover XML.
 *
 * Usage:
 *   php docker/scripts/merge-subprocess-coverage.php \
 *     --base-php <file> --subproc-dir <dir> --run-id <id> --app-root <path> \
 *     --shard <name> --sha <40-hex> [--out-php <file>] [--out-clover <file>]
 */
$options = parseOptions($argv);
$basePhp = $options['base-php'] ?? '';
$subprocDir = $options['subproc-dir'] ?? '';
$runId = $options['run-id'] ?? '';
$appRoot = rtrim($options['app-root'] ?? '', '/');
$shard = $options['shard'] ?? '';
$sha = $options['sha'] ?? '';
$outPhp = $options['out-php'] ?? '';
$outClover = $options['out-clover'] ?? '';

if ($basePhp === '' || ! is_file($basePhp) || $subprocDir === '' || $runId === '' || $appRoot === ''
    || $shard === '' || preg_match('/^[a-f0-9]{40}$/D', $sha) !== 1) {
    fwrite(STDERR, "usage: merge-subprocess-coverage.php --base-php FILE --subproc-dir DIR --run-id ID --app-root PATH --shard NAME --sha HEX [--out-php FILE] [--out-clover FILE]\n");
    exit(64);
}
if ($outPhp === '' && $outClover === '') {
    fwrite(STDERR, "At least one of --out-php or --out-clover must be specified.\n");
    exit(64);
}
if (realpath($subprocDir) !== $subprocDir || ! is_dir($subprocDir)) {
    fwrite(STDERR, "Subprocess coverage directory is missing or a symlink: {$subprocDir}\n");
    exit(1);
}

$allowedAppDir = rtrim((string) realpath($appRoot.'/app'), '/');
if ($allowedAppDir === '' || ! is_dir($allowedAppDir)) {
    fwrite(STDERR, "Application directory not found under --app-root: {$appRoot}/app\n");
    exit(1);
}
$allowedAppPrefix = $allowedAppDir.'/';

$entries = scandir($subprocDir);
if (! is_array($entries)) {
    fwrite(STDERR, "Failed to scan subprocess coverage directory: {$subprocDir}\n");
    exit(1);
}
sort($entries);

/** @var array<string, array<int, int>> $mergedLines */
$mergedLines = [];
$payloadCount = 0;

foreach ($entries as $name) {
    if ($name === '.' || $name === '..') {
        continue;
    }
    if (! str_ends_with($name, '.json')) {
        fwrite(STDERR, "Unexpected or incomplete coverage payload: {$name}\n");
        exit(1);
    }

    $path = $subprocDir.'/'.$name;
    if (is_link($path) || ! is_file($path)) {
        fwrite(STDERR, "Refusing symlink or non-file in subprocess coverage directory: {$name}\n");
        exit(1);
    }

    $raw = file_get_contents($path, length: 8_388_609);
    if (is_string($raw) && strlen($raw) > 8_388_608) {
        fwrite(STDERR, "Oversized coverage payload: {$name}\n");
        exit(1);
    }
    if (! is_string($raw) || trim($raw) === '') {
        fwrite(STDERR, "Empty subprocess coverage payload: {$name}\n");
        exit(1);
    }

    try {
        $decoded = json_decode($raw, associative: true, flags: JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        fwrite(STDERR, "Corrupt JSON in subprocess coverage payload: {$name}\n");
        exit(1);
    }

    if (! is_array($decoded)
        || ($decoded['format'] ?? null) !== 'agelto-subprocess-coverage/v1'
        || ($decoded['run_id'] ?? null) !== $runId
        || ! is_int($decoded['pid'] ?? null) || $decoded['pid'] <= 0
        || ! is_string($decoded['test_id'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $decoded['test_id']) !== 1
        || ! is_array($decoded['files'] ?? null)) {
        fwrite(STDERR, "Invalid format or mismatched run_id in subprocess coverage payload: {$name}\n");
        exit(1);
    }
    if (($decoded['shard'] ?? null) !== $shard) {
        fwrite(STDERR, "Mismatched shard in subprocess coverage payload: {$name}\n");
        exit(1);
    }
    if (($decoded['sha'] ?? null) !== $sha) {
        fwrite(STDERR, "Mismatched SHA in subprocess coverage payload: {$name}\n");
        exit(1);
    }

    foreach ($decoded['files'] as $file => $lines) {
        if (! is_string($file) || ! str_starts_with($file, $allowedAppPrefix) || ! str_ends_with($file, '.php') || str_contains($file, "\0") || ! is_array($lines)) {
            fwrite(STDERR, "Disallowed file path in subprocess coverage payload {$name}: ".(is_string($file) ? $file : '<non-string>')."\n");
            exit(1);
        }

        $resolvedFile = realpath($file);
        if ($resolvedFile !== $file || ! is_file($file)) {
            fwrite(STDERR, "Unresolvable or escaped file path in subprocess coverage payload {$name}: {$file}\n");
            exit(1);
        }

        foreach ($lines as $lineKey => $status) {
            if (! is_int($lineKey) || $lineKey <= 0 || ! in_array($status, [-1, 1], true)) {
                fwrite(STDERR, "Invalid line coverage in {$name}\n");
                exit(1);
            }
            $lineNum = $lineKey;
            if ($status > 0) {
                $mergedLines[$resolvedFile][$lineNum] = 1;
            } elseif ($status === -1 && ! isset($mergedLines[$resolvedFile][$lineNum])) {
                $mergedLines[$resolvedFile][$lineNum] = -1;
            }
        }
    }

    $payloadCount++;
}

$serialized = (new Unserializer)->unserialize($basePhp);
/** @var ProcessedCodeCoverageData $coverageData */
$coverageData = $serialized['codeCoverage'];
$existingBasePath = $serialized['basePath'];

// Restore full paths if the base snapshot used PathReducer so subprocess files match by canonical path.
if ($existingBasePath !== '') {
    $prefix = rtrim($existingBasePath, '/').'/';
    foreach ($coverageData->coveredFiles() as $file) {
        if (! str_starts_with($file, '/')) {
            $coverageData->renameFile($file, $prefix.$file);
        }
    }
}

if ($mergedLines !== []) {
    // PCOV also reports lines excluded by PHPUnit. Keep the parent report's executable
    // line set and only add hits that no parent test has already recorded.
    $parentLines = $coverageData->lineCoverage();
    $hits = [];
    foreach ($mergedLines as $file => $lines) {
        foreach ($lines as $line => $status) {
            if ($status === 1 && ($parentLines[$file][$line] ?? null) === []) {
                $hits[$file][$line] = 1;
            }
        }
    }
    unset($parentLines);
    if ($hits !== []) {
        $coverageData->markCodeAsExecutedByTestCase('agelto.subprocess', RawCodeCoverageData::fromLineCoverage($hits));
    }
}

$updated = $serialized;
$updated['codeCoverage'] = $coverageData;
$updated['basePath'] = '';

if ($outClover !== '') {
    $tmp = $outClover.'.tmp';
    Facade::fromSerializedData($updated)->renderClover($tmp);
    if (! rename($tmp, $outClover)) {
        @unlink($tmp);
        fwrite(STDERR, "Failed to write merged Clover XML file: {$outClover}\n");
        exit(1);
    }
}

if ($outPhp !== '') {
    $phpSnapshot = $updated;
    $phpData = clone $coverageData;
    $phpSnapshot['basePath'] = (new PathReducer)->reduce($phpData);
    $phpSnapshot['codeCoverage'] = $phpData;
    $serializedString = serialize($phpSnapshot);
    $content = '<?php // phpunit/php-code-coverage serialization format '.Serializer::SERIALIZATION_FORMAT.PHP_EOL
        ."return \\unserialize(<<<'END_OF_COVERAGE_SERIALIZATION'".PHP_EOL
        .$serializedString.PHP_EOL
        .'END_OF_COVERAGE_SERIALIZATION'.PHP_EOL
        .');';
    $tmp = $outPhp.'.tmp';
    if (file_put_contents($tmp, $content) !== strlen($content) || ! rename($tmp, $outPhp)) {
        @unlink($tmp);
        fwrite(STDERR, "Failed to write merged coverage PHP file: {$outPhp}\n");
        exit(1);
    }
}

echo json_encode([
    'payloads' => $payloadCount,
    'files' => count($mergedLines),
], JSON_THROW_ON_ERROR).PHP_EOL;
