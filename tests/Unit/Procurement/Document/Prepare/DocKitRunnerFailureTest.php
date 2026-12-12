<?php

declare(strict_types=1);

use App\Enums\Procurement\Prepare\DocKitFailure;
use App\Services\Procurement\Prepare\Tools\DocKitRunner;

/** Подменяет `agelto-doc-kit` shell-скриптом, чтобы детерминированно воспроизвести отказы. */
function makeFakeDocKitBinary(string $dir, string $body): string
{
    $path = $dir.'/doc-kit-'.bin2hex(random_bytes(3));
    file_put_contents($path, "#!/bin/sh\n{$body}\n");
    chmod($path, 0755);

    return $path;
}

beforeEach(function (): void {
    $this->docKitDir = sys_get_temp_dir().'/dockit-'.bin2hex(random_bytes(4));
    mkdir($this->docKitDir);
    $this->docKitInput = $this->docKitDir.'/estimate.pdf';
    file_put_contents($this->docKitInput, '%PDF-1.7');
});

afterEach(function (): void {
    array_map(unlink(...), glob($this->docKitDir.'/*') ?: []);
    rmdir($this->docKitDir);
});

test('отсутствующий бинарь и исчезнувший входной файл возвращают типизированный отказ', function (): void {
    $runner = new DocKitRunner($this->docKitDir.'/absent');
    expect($runner->prepareReferenceBundle($this->docKitInput))->toBe(DocKitFailure::Unavailable);

    $runner = new DocKitRunner(makeFakeDocKitBinary($this->docKitDir, 'echo ok'));
    expect($runner->inspect($this->docKitDir.'/gone.pdf'))->toBe(DocKitFailure::MissingInput);
});

test('зависший doc-kit возвращает Timeout вместо неперехваченного исключения', function (): void {
    $runner = new DocKitRunner(makeFakeDocKitBinary($this->docKitDir, 'exec sleep 5'), timeoutSeconds: 0.3);

    expect($runner->prepareReferenceBundle($this->docKitInput))->toBe(DocKitFailure::Timeout);
});

test('битый документ и мусорный вывод различаются по типу отказа', function (): void {
    $crashing = new DocKitRunner(makeFakeDocKitBinary($this->docKitDir, 'echo "pdftotext failed: Syntax Error" >&2; exit 1'));
    expect($crashing->prepareReferenceBundle($this->docKitInput))->toBe(DocKitFailure::ExitFailure)
        ->and($crashing->inspect($this->docKitInput))->toBe(DocKitFailure::ExitFailure);

    $garbage = new DocKitRunner(makeFakeDocKitBinary($this->docKitDir, 'echo "not json"'));
    expect($garbage->inspect($this->docKitInput))->toBe(DocKitFailure::MalformedOutput);

    $list = new DocKitRunner(makeFakeDocKitBinary($this->docKitDir, 'echo "[1,2]"'));
    expect($list->inspect($this->docKitInput))->toBe(DocKitFailure::MalformedOutput);

    $blank = new DocKitRunner(makeFakeDocKitBinary($this->docKitDir, 'printf "\n"'));
    expect($blank->prepareReferenceBundle($this->docKitInput))->toBe(DocKitFailure::MalformedOutput);
});

test('код выхода 2 у validate-estimate возвращается как валидный отчёт', function (): void {
    $runner = new DocKitRunner(makeFakeDocKitBinary($this->docKitDir, 'echo \'{"ok": false, "errors": ["sum mismatch"]}\'; exit 2'));

    expect($runner->validateEstimateJson($this->docKitInput))->toBe(['ok' => false, 'errors' => ['sum mismatch']]);
});

test('prepare-reference передаёт точный лимит и отклоняет лишний байт даже для UTF-8', function (): void {
    $args = new DocKitRunner(makeFakeDocKitBinary($this->docKitDir, 'printf "%s" "$4"'));
    expect($args->prepareReferenceBundle($this->docKitInput, maxBytes: 13))->toBe('13');

    $runner = new DocKitRunner(makeFakeDocKitBinary($this->docKitDir, 'printf "Яя"'));
    expect($runner->prepareReferenceBundle($this->docKitInput, maxBytes: 4))->toBe('Яя')
        ->and($runner->prepareReferenceBundle($this->docKitInput, maxBytes: 3))->toBe(DocKitFailure::MalformedOutput);
});
