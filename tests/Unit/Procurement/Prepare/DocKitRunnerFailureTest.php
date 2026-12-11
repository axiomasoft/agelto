<?php

declare(strict_types=1);

namespace Tests\Unit\Procurement\Prepare;

use App\Enums\Procurement\Prepare\DocKitFailure;
use App\Services\Procurement\Prepare\Tools\DocKitRunner;
use Tests\TestCase;

/** Подменяет `agelto-doc-kit` shell-скриптом, чтобы детерминированно воспроизвести отказы. */
final class DocKitRunnerFailureTest extends TestCase
{
    private string $dir;

    private string $input;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/dockit-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->input = $this->dir.'/estimate.pdf';
        file_put_contents($this->input, '%PDF-1.7');
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    public function test_missing_binary_and_missing_input_are_reported(): void
    {
        $runner = new DocKitRunner($this->dir.'/absent');
        self::assertSame(DocKitFailure::Unavailable, $runner->prepareReferenceBundle($this->input));

        $runner = new DocKitRunner($this->fakeBinary('echo ok'));
        self::assertSame(DocKitFailure::MissingInput, $runner->inspect($this->dir.'/gone.pdf'));
    }

    public function test_hung_tool_times_out_instead_of_throwing(): void
    {
        $runner = new DocKitRunner($this->fakeBinary('exec sleep 5'), timeoutSeconds: 0.3);

        self::assertSame(DocKitFailure::Timeout, $runner->prepareReferenceBundle($this->input));
    }

    public function test_corrupt_document_and_garbage_output_are_distinguished(): void
    {
        $crashing = new DocKitRunner($this->fakeBinary('echo "pdftotext failed: Syntax Error" >&2; exit 1'));
        self::assertSame(DocKitFailure::ExitFailure, $crashing->prepareReferenceBundle($this->input));
        self::assertSame(DocKitFailure::ExitFailure, $crashing->inspect($this->input));

        $garbage = new DocKitRunner($this->fakeBinary('echo "not json"'));
        self::assertSame(DocKitFailure::MalformedOutput, $garbage->inspect($this->input));

        $list = new DocKitRunner($this->fakeBinary('echo "[1,2]"'));
        self::assertSame(DocKitFailure::MalformedOutput, $list->inspect($this->input));

        $blank = new DocKitRunner($this->fakeBinary('printf "\n"'));
        self::assertSame(DocKitFailure::MalformedOutput, $blank->prepareReferenceBundle($this->input));
    }

    public function test_invalid_estimate_report_is_still_returned(): void
    {
        $runner = new DocKitRunner($this->fakeBinary('echo \'{"ok": false, "errors": ["sum mismatch"]}\'; exit 2'));

        self::assertSame(['ok' => false, 'errors' => ['sum mismatch']], $runner->validateEstimateJson($this->input));
    }

    private function fakeBinary(string $body): string
    {
        $path = $this->dir.'/doc-kit-'.bin2hex(random_bytes(3));
        file_put_contents($path, "#!/bin/sh\n{$body}\n");
        chmod($path, 0755);

        return $path;
    }
}
