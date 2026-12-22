<?php

declare(strict_types=1);

use App\Repositories\Procurement\Document\Storage\DocumentBackpressure;
use Illuminate\Support\Facades\DB;

test('два порога оставляют место для подготовки и не мешают разбору', function (): void {
    config(['documents.backpressure.max_downloaded' => 0, 'documents.backpressure.max_prepared' => 0,
        'documents.backpressure.download_bytes' => 100, 'documents.backpressure.prepare_bytes' => 120]);
    DB::shouldReceive('selectOne')->times(5)->andReturn(
        (object) ['unpaused' => true, 'db_ms' => 1000, 'bytes' => 100], (object) ['unpaused' => true, 'db_ms' => 1000, 'bytes' => 100], (object) ['unpaused' => true, 'db_ms' => 1000, 'bytes' => 120],
        (object) ['unpaused' => true, 'db_ms' => 1000, 'bytes' => 119], (object) ['unpaused' => true, 'db_ms' => 1000, 'bytes' => 99],
    );
    $pressure = new DocumentBackpressure;
    expect($pressure->paused('download'))->toBeTrue()
        ->and($pressure->paused('prepare'))->toBeFalse()
        ->and($pressure->paused('prepare'))->toBeTrue()
        ->and($pressure->paused('analysis'))->toBeFalse()
        ->and($pressure->paused('publication'))->toBeFalse()
        ->and($pressure->paused('acquisition'))->toBeFalse()
        ->and($pressure->paused('prepare'))->toBeFalse()
        ->and($pressure->paused('download'))->toBeFalse();
});

test('некорректные лимиты не отключают ограничение молча', function (int $download, int $prepare): void {
    config(['documents.backpressure.download_bytes' => $download, 'documents.backpressure.prepare_bytes' => $prepare]);
    expect(fn () => (new DocumentBackpressure)->paused('download'))->toThrow(InvalidArgumentException::class);
})->with([[-1, 0], [10, 10], [10, 9], [0, 100]]);

test('ноль отключает пороги без обращения к хранилищу', function (): void {
    config(['documents.backpressure.max_downloaded' => 0, 'documents.backpressure.max_prepared' => 0,
        'documents.backpressure.download_bytes' => 0, 'documents.backpressure.prepare_bytes' => 0]);
    DB::shouldReceive('selectOne')->never();
    $pressure = new DocumentBackpressure;
    expect($pressure->paused('download'))->toBeFalse()->and($pressure->paused('prepare'))->toBeFalse();
});

test('размер партии учитывает занятое место и работы в полёте', function (int $width): void {
    config(['documents.backpressure.max_downloaded' => 10, 'documents.backpressure.max_prepared' => 20,
        'documents.backpressure.download_bytes' => 0, 'documents.backpressure.prepare_bytes' => 0]);
    DB::shouldReceive('selectOne')->times(4)->andReturn(
        (object) ['unpaused' => true, 'db_ms' => 1000, 'downloaded' => 6, 'prepared' => 19],
        (object) ['unpaused' => true, 'db_ms' => 2000, 'downloaded' => 6, 'prepared' => 19],
        (object) ['unpaused' => true, 'db_ms' => 3000, 'downloaded' => 6, 'prepared' => 17],
        (object) ['unpaused' => true, 'db_ms' => 4000, 'downloaded' => 6, 'prepared' => 20],
    );
    $pressure = new DocumentBackpressure;
    expect($pressure->grantLimit('download', $width, 2))->toBe(min(2, $width))
        ->and($pressure->grantLimit('download', $width, 4))->toBe(0)
        ->and($pressure->grantLimit('prepare', $width, 2))->toBe(1)
        ->and($pressure->grantLimit('prepare', $width, 0))->toBe(0)
        ->and($pressure->grantLimit('analysis', $width, 1))->toBe($width)
        ->and($pressure->grantLimit('publication', $width, 1))->toBe($width);
})->with([1, 4, 20, 100]);
