<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

/** @param list<string> $arguments */
function runVdsProxySetup(array $arguments): Process
{
    $process = new Process(['bash', base_path('scripts/setup-ru-vds-proxy.sh'), ...$arguments]);
    $process->run();

    return $process;
}

test('setup-ru-vds-proxy.sh отклоняет значения, которые дописали бы директивы в 3proxy.cfg, ещё до проверки root', function (array $arguments, string $option): void {
    $process = runVdsProxySetup($arguments);

    expect($process->getExitCode())->toBe(2)
        ->and($process->getErrorOutput())->toContain("Недопустимое значение {$option}");
})->with([
    'перевод строки в --user' => [['--user', "agelto\nallow *"], '--user'],
    'пробел в --password' => [['--password', 'long-enough pass'], '--password'],
    'порт вне диапазона' => [['--socks-port', '70000'], '--socks-port'],
    'не IPv4 в --ips' => [['--ips', '198.51.100.10,$(id)'], '--ips'],
    'маска /33 в --allow-from' => [['--allow-from', '203.0.113.0/33'], '--allow-from'],
    'нулевой maxconn' => [['--maxconn', '0'], '--maxconn'],
]);

test('setup-ru-vds-proxy.sh пропускает корректные значения дальше, к проверке root', function (): void {
    if (posix_geteuid() === 0) {
        $this->markTestSkipped('Под root скрипт начал бы реальную установку.');
    }

    $process = runVdsProxySetup(['--ips', '198.51.100.10', '--allow-from', '203.0.113.0/24,192.0.2.7', '--password', 'abcdefghijklmn']);

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain('Запустите скрипт от root.');
});

test('setup-ru-vds-proxy.sh сверяет исходники 3proxy с зафиксированным SHA-256 перед сборкой', function (): void {
    $script = (string) file_get_contents(base_path('scripts/setup-ru-vds-proxy.sh'));

    expect($script)->toMatch('/[0-9a-f]{64}  \$BUILD_DIR\/3proxy\.tar\.gz" \| sha256sum -c/')
        ->not->toMatch('/curl[^\n]*\| *tar/');
});
