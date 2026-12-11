<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Tools;

use Symfony\Component\Process\Process;

/**
 * Thin PHP wrapper around the compiled Rust CLI `agelto-doc-kit` (`tools/doc-kit`).
 * Used both for deterministic document pre-inspection and for generating compact
 * `role: reference` bundles attached alongside raw PDF/Excel files in AgentHub CLI jobs.
 */
final readonly class DocKitRunner
{
    public function __construct(
        private ?string $binaryPath = null,
        private float $timeoutSeconds = 30.0,
    ) {}

    public function binary(): ?string
    {
        $configured = $this->binaryPath ?? config('llm.agenthub.doc_kit_binary');
        $candidates = array_filter([
            is_string($configured) && trim($configured) !== '' ? trim($configured) : null,
            base_path('tools/doc-kit/target/release/agelto-doc-kit'),
            base_path('tools/doc-kit/target/debug/agelto-doc-kit'),
        ]);

        foreach ($candidates as $path) {
            if (is_file($path) && is_executable($path)) {
                return $path;
            }
        }

        return null;
    }

    public function isAvailable(): bool
    {
        return $this->binary() !== null;
    }

    /** @return array<string, mixed>|null */
    public function inspect(string $filePath): ?array
    {
        $binary = $this->binary();
        if ($binary === null || ! is_file($filePath)) {
            return null;
        }

        $process = new Process([$binary, 'inspect', $filePath]);
        $process->setTimeout($this->timeoutSeconds);
        $process->run();

        if (! $process->isSuccessful()) {
            return null;
        }

        $decoded = json_decode($process->getOutput(), true);

        return self::asStringKeyedMap($decoded);
    }

    public function prepareReferenceBundle(
        string $filePath,
        ?string $pages = null,
        int $maxBytes = 2_097_152,
    ): ?string {
        $binary = $this->binary();
        if ($binary === null || ! is_file($filePath)) {
            return null;
        }

        $args = [$binary, 'prepare-reference', $filePath, '--max-bytes', (string) max(65_536, $maxBytes)];
        if ($pages !== null && trim($pages) !== '') {
            $args[] = '--pages';
            $args[] = trim($pages);
        }

        $process = new Process($args);
        $process->setTimeout($this->timeoutSeconds);
        $process->run();

        if (! $process->isSuccessful()) {
            return null;
        }

        $output = $process->getOutput();

        return trim($output) !== '' ? $output : null;
    }

    /** @return array<string, mixed>|null */
    public function validateEstimateJson(string $jsonFilePath): ?array
    {
        $binary = $this->binary();
        if ($binary === null || ! is_file($jsonFilePath)) {
            return null;
        }

        $process = new Process([$binary, 'validate-estimate', $jsonFilePath]);
        $process->setTimeout($this->timeoutSeconds);
        $process->run();

        $decoded = json_decode($process->getOutput(), true);

        return self::asStringKeyedMap($decoded);
    }

    /** @return array<string, mixed>|null */
    private static function asStringKeyedMap(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }
        $out = [];
        foreach ($value as $k => $v) {
            if (is_string($k)) {
                $out[$k] = $v;
            }
        }

        return $out;
    }
}
