<?php

declare(strict_types=1);

/**
 * Deterministically recomputes SHA-256 hashes in ProcessCore baseline manifests
 * (`tests/Fixtures/ProcessCore/Llm/acceptance-v1.json`,
 *  `tests/Fixtures/ProcessCore/runtime-inputs.json`, and
 *  `tests/Fixtures/ProcessCore/manifest.json`).
 *
 * Usage:
 *   php tests/Support/ProcessCore/refresh-baseline.php [--check]
 */
$checkOnly = ($argv[1] ?? null) === '--check';
if (count($argv) > 2 || (count($argv) === 2 && ! $checkOnly)) {
    fwrite(STDERR, "Usage: refresh-baseline.php [--check]\n");
    exit(64);
}

/**
 * @param  list<array<string, mixed>>  $entries
 * @param  array<string, string>  $hashOverrides
 * @return array{0: list<array<string, mixed>>, 1: int}
 */
$refreshEntries = static function (string $root, mixed $entries, string $pathKey, string $label, array $hashOverrides = []): array {
    if (! is_array($entries)) {
        throw new RuntimeException("Invalid {$label} list: expected array");
    }

    $updated = 0;
    $normalized = [];

    foreach ($entries as $index => $entry) {
        if (! is_array($entry)) {
            throw new RuntimeException("Invalid {$label} entry at index {$index}");
        }

        $relativePath = $entry[$pathKey] ?? null;
        if (! is_string($relativePath) || $relativePath === '') {
            throw new RuntimeException("Invalid {$label} entry at index {$index}");
        }

        $fullPath = $root.'/'.$relativePath;
        if (! is_file($fullPath)) {
            throw new RuntimeException("Missing {$label} file: {$relativePath}");
        }

        $actual = $hashOverrides[$relativePath] ?? hash_file('sha256', $fullPath);
        if (! is_string($actual)) {
            throw new RuntimeException("Failed to hash {$label} file: {$relativePath}");
        }

        if (($entry['sha256'] ?? null) !== $actual) {
            $entry['sha256'] = $actual;
            $updated++;
        }

        $normalized[] = $entry;
    }

    return [$normalized, $updated];
};

$readJson = static function (string $path, string $label): array {
    if (! is_file($path)) {
        throw new RuntimeException("Missing {$label} manifest: {$path}");
    }

    $contents = file_get_contents($path);
    if (! is_string($contents)) {
        throw new RuntimeException("Failed to read {$label} manifest: {$path}");
    }

    $decoded = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
    if (! is_array($decoded)) {
        throw new RuntimeException("Invalid {$label} manifest JSON: {$path}");
    }

    return $decoded;
};

$encodeJson = static fn (array $payload): string => json_encode(
    $payload,
    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
)."\n";

$writeJsonAtomic = static function (string $path, string $encoded): void {
    $dir = dirname($path);
    $tmpPath = tempnam($dir, '.refresh-baseline-');
    if ($tmpPath === false) {
        throw new RuntimeException("Failed to create temporary file in {$dir}");
    }

    $written = false;

    try {
        $bytes = file_put_contents($tmpPath, $encoded);
        if ($bytes !== strlen($encoded)) {
            throw new RuntimeException("Failed to write complete payload to {$tmpPath}");
        }

        $perms = @fileperms($path);
        @chmod($tmpPath, is_int($perms) ? ($perms & 0777) : 0644);

        if (! rename($tmpPath, $path)) {
            throw new RuntimeException("Failed to atomically replace {$path}");
        }

        $written = true;
    } finally {
        if (! $written && is_file($tmpPath)) {
            @unlink($tmpPath);
        }
    }
};

$root = dirname(__DIR__, 3);

try {
    $acceptanceRelPath = 'tests/Fixtures/ProcessCore/Llm/acceptance-v1.json';
    $acceptancePath = $root.'/'.$acceptanceRelPath;
    $acceptance = $readJson($acceptancePath, 'acceptance-v1');
    [$acceptanceInputs, $acceptanceUpdated] = $refreshEntries($root, $acceptance['inputs'] ?? null, 'path', 'acceptance-v1 input');
    $acceptance['inputs'] = $acceptanceInputs;

    $runtimeRelPath = 'tests/Fixtures/ProcessCore/runtime-inputs.json';
    $runtimePath = $root.'/'.$runtimeRelPath;
    $runtime = $readJson($runtimePath, 'runtime-inputs');
    [$runtimeFiles, $runtimeUpdated] = $refreshEntries($root, $runtime['files'] ?? null, 'source', 'runtime-inputs');
    $runtime['files'] = $runtimeFiles;

    $encodedByPath = [];
    $manifestHashOverrides = [];
    if (! $checkOnly) {
        if ($acceptanceUpdated > 0) {
            $acceptance['contract_hashes_refreshed_at'] = gmdate('Y-m-d');
            $acceptanceEncoded = $encodeJson($acceptance);
            $encodedByPath[$acceptancePath] = $acceptanceEncoded;
            $manifestHashOverrides[$acceptanceRelPath] = hash('sha256', $acceptanceEncoded);
        }

        if ($runtimeUpdated > 0) {
            $runtimeEncoded = $encodeJson($runtime);
            $encodedByPath[$runtimePath] = $runtimeEncoded;
            $manifestHashOverrides[$runtimeRelPath] = hash('sha256', $runtimeEncoded);
        }
    }

    $manifestPath = $root.'/tests/Fixtures/ProcessCore/manifest.json';
    $manifest = $readJson($manifestPath, 'manifest');
    [$contractFixtures, $manifestUpdated] = $refreshEntries($root, $manifest['contract_fixtures'] ?? null, 'path', 'manifest contract_fixtures', $manifestHashOverrides);
    $manifest['contract_fixtures'] = $contractFixtures;

    if ($checkOnly) {
        echo json_encode([
            'stale_runtime_inputs' => $runtimeUpdated,
            'stale_acceptance_inputs' => $acceptanceUpdated,
            'stale_contract_fixtures' => $manifestUpdated,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;

        exit(($runtimeUpdated === 0 && $acceptanceUpdated === 0 && $manifestUpdated === 0) ? 0 : 1);
    }

    foreach ($encodedByPath as $path => $encoded) {
        $writeJsonAtomic($path, $encoded);
    }

    if ($manifestUpdated > 0) {
        $writeJsonAtomic($manifestPath, $encodeJson($manifest));
    }

    echo json_encode([
        'updated_runtime_inputs' => $runtimeUpdated,
        'updated_acceptance_inputs' => $acceptanceUpdated,
        'updated_contract_fixtures' => $manifestUpdated,
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;

    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage()."\n");
    exit(1);
}
