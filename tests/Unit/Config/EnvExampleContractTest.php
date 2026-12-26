<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/** @return list<string> */
function envExampleKeys(): array
{
    preg_match_all('/^#? ?([A-Z][A-Z0-9_]+)=/m', (string) file_get_contents(dirname(__DIR__, 3).'/.env.example'), $matches);

    return array_values(array_unique($matches[1]));
}

/** @return array<string, true> */
function envKeysReadIn(Finder $files): array
{
    $keys = [];
    foreach ($files as $file) {
        preg_match_all("/\\b(?:env|secret)\\((?:key: )?'([A-Z][A-Z0-9_]+)'/", $file->getContents(), $matches);
        foreach ($matches[1] as $key) {
            $keys[$key] = true;
        }
    }

    return $keys;
}

test('.env.example не содержит переменных, которые никто не читает', function (): void {
    $read = envKeysReadIn(Finder::create()->files()->name('*.php')->in([dirname(__DIR__, 3).'/config', dirname(__DIR__, 3).'/vendor/laravel/framework/config']));
    $compose = '';
    foreach (glob(dirname(__DIR__, 3).'/docker-compose*.yml') ?: [] as $file) {
        $compose .= (string) file_get_contents($file);
    }

    // Read directly by `php artisan serve`, not through config.
    $runtimeOnly = ['PHP_CLI_SERVER_WORKERS'];

    $unread = array_values(array_filter(
        envExampleKeys(),
        static fn (string $key): bool => ! isset($read[$key]) && ! str_contains($compose, $key) && ! in_array($key, $runtimeOnly, true),
    ));

    expect($unread)->toBe([]);
});

test('.env.example перечисляет все переменные из config/*.php, кроме штатных переменных пакетов', function (): void {
    $packageDefaults = envKeysReadIn(Finder::create()->files()->name('*.php')->path('/^[^\/]+\/[^\/]+\/config\//')->in(dirname(__DIR__, 3).'/vendor'));
    $skeletonOnly = ['CACHE_LIMITER_STORE', 'POSTMARK_API_KEY', 'RESEND_API_KEY'];
    $documented = array_flip(envExampleKeys());

    $missing = array_values(array_filter(
        array_keys(envKeysReadIn(Finder::create()->files()->name('*.php')->in(dirname(__DIR__, 3).'/config'))),
        static fn (string $key): bool => ! isset($documented[$key]) && ! isset($packageDefaults[$key]) && ! in_array($key, $skeletonOnly, true),
    ));

    expect($missing)->toBe([]);
});
