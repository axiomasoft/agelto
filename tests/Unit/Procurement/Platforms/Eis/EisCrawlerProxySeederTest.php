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

test('EisCrawlerProxySeeder::parseProxyListJson отклоняет пустой список, неполные записи и дубликаты browser_profile', function (): void {
    expect(fn () => EisCrawlerProxySeeder::parseProxyListJson('{"proxies":[]}'))
        ->toThrow(RuntimeException::class, 'at least one enabled')
        ->and(fn () => EisCrawlerProxySeeder::parseProxyListJson('{"proxies":[{"url":"http://192.0.2.10:9999"}]}'))
        ->toThrow(RuntimeException::class, 'authenticated')
        ->and(fn () => EisCrawlerProxySeeder::parseProxyListJson('{"proxies":[{"protocol":"socks5","host":"192.0.2.10","port":9999,"username":"u"}]}'))
        ->toThrow(RuntimeException::class, 'structured proxy entry')
        ->and(fn () => EisCrawlerProxySeeder::parseProxyListJson(json_encode([
            'proxies' => [
                ['browser_profile' => 'eis-1', 'url' => 'socks5://u1:p1@192.0.2.10:9999'],
                ['browser_profile' => 'eis-1', 'url' => 'socks5://u2:p2@192.0.2.11:9999'],
            ],
        ], JSON_THROW_ON_ERROR)))
        ->toThrow(RuntimeException::class, 'Duplicate browser_profile');
});

test('EisCrawlerProxySeeder::parseProxyListJson использует browser_profile как стабильный ключ маршрута при смене IP', function (): void {
    $first = EisCrawlerProxySeeder::parseProxyListJson(json_encode([
        'proxies' => [
            ['browser_profile' => 'eis-1', 'protocol' => 'socks5', 'host' => '192.0.2.10', 'port' => 9999, 'username' => 'u1', 'password' => 'p1'],
        ],
    ], JSON_THROW_ON_ERROR));

    $replaced = EisCrawlerProxySeeder::parseProxyListJson(json_encode([
        'proxies' => [
            ['browser_profile_id' => 'eis-1', 'protocol' => 'socks5', 'host' => '198.51.100.20', 'port' => 1080, 'username' => 'u2', 'password' => 'p2'],
        ],
    ], JSON_THROW_ON_ERROR));

    expect(array_keys($first))->toBe(['profile:eis-1'])
        ->and(array_keys($replaced))->toBe(['profile:eis-1'])
        ->and($replaced['profile:eis-1']['browser_profile'])->toBe('eis-1')
        ->and($replaced['profile:eis-1']['host'])->toBe('198.51.100.20');
});
