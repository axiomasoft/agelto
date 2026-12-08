<?php

declare(strict_types=1);

use Database\Seeders\Platforms\Eis\EisCrawlerProxySeeder;
use Proxyma\Domain\Catalog\ProxyProtocol;

test('EisCrawlerProxySeeder::parseProxyListJson разбирает структурированный формат и URL, пропускает disabled и дедуплицирует', function (): void {
    $json = json_encode([
        'proxies' => [
            [
                'protocol' => 'socks5',
                'host' => '192.0.2.10',
                'port' => 9999,
                'username' => 'user1',
                'password' => 'pass1',
                'enabled' => true,
            ],
            [
                'protocol' => 'socks5',
                'host' => '192.0.2.11',
                'port' => 1080,
                'username' => 'user2',
                'password' => 'pass2',
                'enabled' => false,
            ],
            'https://user3:p%40ss3@192.0.2.12:8443',
            ['url' => 'http://user4:pass4@192.0.2.13:8080', 'enabled' => true],
            ['url' => 'socks5://user1:pass1@192.0.2.10:9999'],
        ],
    ], JSON_THROW_ON_ERROR);

    $parsed = EisCrawlerProxySeeder::parseProxyListJson($json);

    expect(array_keys($parsed))->toBe([
        'http://192.0.2.13:8080',
        'https://192.0.2.12:8443',
        'socks5://192.0.2.10:9999',
    ])
        ->and($parsed['socks5://192.0.2.10:9999']['protocol'])->toBe(ProxyProtocol::Socks5)
        ->and($parsed['socks5://192.0.2.10:9999']['port'])->toBe(9999)
        ->and($parsed['socks5://192.0.2.10:9999']['user'])->toBe('user1')
        ->and($parsed['https://192.0.2.12:8443']['protocol'])->toBe(ProxyProtocol::Https)
        ->and($parsed['https://192.0.2.12:8443']['pass'])->toBe('p@ss3')
        ->and($parsed['http://192.0.2.13:8080']['protocol'])->toBe(ProxyProtocol::Http);
});

test('EisCrawlerProxySeeder::parseProxyListJson отклоняет пустой список и неполные записи', function (): void {
    expect(fn () => EisCrawlerProxySeeder::parseProxyListJson('{"proxies":[]}'))
        ->toThrow(RuntimeException::class, 'at least one enabled')
        ->and(fn () => EisCrawlerProxySeeder::parseProxyListJson('{"proxies":[{"url":"http://192.0.2.10:9999"}]}'))
        ->toThrow(RuntimeException::class, 'authenticated')
        ->and(fn () => EisCrawlerProxySeeder::parseProxyListJson('{"proxies":[{"protocol":"socks5","host":"192.0.2.10","port":9999,"username":"u"}]}'))
        ->toThrow(RuntimeException::class, 'structured proxy entry');
});
