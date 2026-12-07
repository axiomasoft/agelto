<?php

declare(strict_types=1);

use App\Services\Procurement\Health\PlatformCertificateCheck;
use App\Services\Procurement\SourceTlsTrust;
use Symfony\Component\Finder\Finder;

test('хост из карты возвращает verify с путём бандла', function (): void {
    config(['outbound.http.tls_bundles' => ['zakupki.gov.ru' => '/etc/ssl/certs/russian-trusted-ca.pem']]);

    $options = (new SourceTlsTrust)->optionsFor('zakupki.gov.ru');

    expect($options)->toBe(['verify' => '/etc/ssl/certs/russian-trusted-ca.pem']);
});

test('хост вне карты возвращает массив без verify', function (): void {
    config(['outbound.http.tls_bundles' => ['zakupki.gov.ru' => '/etc/ssl/certs/russian-trusted-ca.pem']]);

    $options = (new SourceTlsTrust)->optionsFor('example.com');

    expect($options)->toBe([]);
});

test('пустая карта — системный трест для любого хоста', function (): void {
    config(['outbound.http.tls_bundles' => []]);

    $options = (new SourceTlsTrust)->optionsFor('zakupki.gov.ru');

    expect($options)->toBe([]);
});

test('проверка площадки принимает точный набор сертификатов и обнаруживает лишний отпечаток', function (): void {
    $health = app(PlatformCertificateCheck::class);
    $pins = config()->array('platforms.eis.readiness.certificates')['zakupki.gov.ru'];
    expect($health->check('eis'))->toHaveCount(count($pins));
    config(['platforms.example.readiness.certificates' => ['zakupki.gov.ru' => [$pins[0]]]]);
    expect(fn () => $health->check('example'))->toThrow(InvalidArgumentException::class, 'fingerprints differ')
        ->and($health->check('eis'))->toHaveCount(count($pins));
});

test('в app/ нет verify со значением false ни в одном файле', function (): void {
    $violations = [];

    foreach (Finder::create()->files()->in([base_path('app'), base_path('config')])->name('*.php') as $file) {
        if (preg_match('/[\'"]verify[\'"]\s*=>\s*false/', $file->getContents()) === 1) {
            $violations[] = $file->getRelativePathname();
        }
    }

    expect($violations)->toBe([]);
});

test('wildcard *.zakupki.gov.ru покрывает файловые поддомены и отклоняет похожие домены', function (): void {
    config([
        'outbound.http.tls_bundles' => [
            'zakupki.gov.ru' => '/etc/ssl/certs/russian-trusted-ca.pem',
            '*.zakupki.gov.ru' => '/etc/ssl/certs/russian-trusted-ca.pem',
        ],
    ]);

    $trust = new SourceTlsTrust;
    expect($trust->optionsFor('filestore.zakupki.gov.ru'))->toBe(['verify' => '/etc/ssl/certs/russian-trusted-ca.pem'])
        ->and($trust->optionsFor('epz.zakupki.gov.ru'))->toBe(['verify' => '/etc/ssl/certs/russian-trusted-ca.pem'])
        ->and($trust->optionsFor('storage.zakupki.gov.ru'))->toBe(['verify' => '/etc/ssl/certs/russian-trusted-ca.pem'])
        ->and($trust->optionsFor('rus-ssl.zakupki.gov.ru'))->toBe(['verify' => '/etc/ssl/certs/russian-trusted-ca.pem'])
        ->and($trust->optionsFor('evilzakupki.gov.ru'))->toBe([]);
});

test('config/platforms/eis.php читает отпечатки SHA-256 как из строкового, так и из объектного формата eis-ca.json', function (): void {
    $pins = config()->array('platforms.eis.readiness.certificates')['zakupki.gov.ru'];
    expect($pins)->toBeArray()->not->toBeEmpty();
    foreach ($pins as $pin) {
        expect($pin)->toBeString()->toMatch('/^[0-9a-f]{64}$/');
    }
});
