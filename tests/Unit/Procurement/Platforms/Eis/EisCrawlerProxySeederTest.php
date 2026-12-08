<?php

declare(strict_types=1);

use Database\Seeders\Platforms\Eis\EisCrawlerProxySeeder;
use Proxyma\Domain\Catalog\ProxyProtocol;

test('EisCrawlerProxySeeder::parseProxyListJson разбирает http/https/socks5, пропускает disabled и дедуплицирует', function (): void {
    $json = json_encode([
        'proxies' => [
            ['url' => 'http://user1:pass1@192.0.2.10:9999', 'enabled' => true],
            ['url' => 'socks5://user2:pass2@192.0.2.11:1080', 'enabled' => false],
            'https://user3:p%40ss3@192.0.2.12:8443',
            ['url' => 'http://user1:pass1@192.0.2.10:9999'],
        ],
    ], JSON_THROW_ON_ERROR);

    $parsed = EisCrawlerProxySeeder::parseProxyListJson($json);

    expect(array_keys($parsed))->toBe([
        'http://192.0.2.10:9999',
        'https://192.0.2.12:8443',
    ])
        ->and($parsed['http://192.0.2.10:9999']['protocol'])->toBe(ProxyProtocol::Http)
        ->and($parsed['http://192.0.2.10:9999']['port'])->toBe(9999)
        ->and($parsed['https://192.0.2.12:8443']['protocol'])->toBe(ProxyProtocol::Https)
        ->and($parsed['https://192.0.2.12:8443']['pass'])->toBe('p@ss3');
});

test('EisCrawlerProxySeeder::parseProxyListJson отклоняет пустой список и прокси без авторизации', function (): void {
    expect(fn () => EisCrawlerProxySeeder::parseProxyListJson('{"proxies":[]}'))
        ->toThrow(RuntimeException::class, 'at least one enabled')
        ->and(fn () => EisCrawlerProxySeeder::parseProxyListJson('{"proxies":[{"url":"http://192.0.2.10:9999"}]}'))
        ->toThrow(RuntimeException::class, 'authenticated');
});
