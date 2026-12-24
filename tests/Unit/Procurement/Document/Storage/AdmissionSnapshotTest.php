<?php

declare(strict_types=1);

use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Repositories\Procurement\Document\Admission\ResumeBudget;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Repositories\Procurement\Document\Storage\DocumentBackpressure;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Document\Admission\AdmissionSnapshot;
use App\Services\Procurement\Document\Admission\BlockRegistry;
use App\Services\Procurement\Document\Admission\DiskBudget;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

test('снимок обеих стадий читает один срез и истекает через интервал feed', function (): void {
    config(['documents.backpressure.max_downloaded' => 10, 'documents.backpressure.max_prepared' => 10,
        'documents.backpressure.download_bytes' => 100, 'documents.backpressure.prepare_bytes' => 120,
        'process.daemons.feed.tick_seconds' => 2]);
    DB::shouldReceive('selectOne')->once()->andReturn((object) ['db_ms' => 1000, 'unpaused' => true, 'downloaded' => 7, 'prepared' => 8, 'bytes' => 100]);
    $decision = (new DocumentBackpressure)->snapshot();
    expect($decision->id)->toHaveLength(64)
        ->and($decision->expired(2999))->toBeFalse()
        ->and($decision->expired(3000))->toBeTrue()
        ->and($decision->reason('download'))->toBe('bytes')
        ->and($decision->grantLimit('download', 10, 0))->toBe(0)
        ->and($decision->grantLimit('prepare', 10, 1))->toBe(1)
        ->and($decision->reason('prepare', 2))->toBe('slots')
        ->and($decision->grantLimit('publication', 10, 9))->toBe(10);
});

test('реестр закрывает каждый BlockedReason и сохраняет неизвестный исход в active', function (): void {
    expect(array_keys(BlockRegistry::all()))->toBe(array_column(BlockedReason::cases(), 'value'))
        ->and(BlockRegistry::classify(null))->toBe('active')
        ->and(BlockRegistry::classify('future_code'))->toBe('active')
        ->and(BlockRegistry::classify('provider_result_unknown'))->toBe('active')
        ->and(BlockRegistry::classify('policy_review'))->toBe('active')
        ->and(BlockRegistry::classify('invalid_recipe_configuration'))->toBe('gate')
        ->and(BlockRegistry::classify('document_quality'))->toBe('operator');
});

test('классификация запрещена без защиты диска и конечных порогов', function (bool $guard, int $download, int $prepare): void {
    config(['documents.backpressure.classified' => true, 'documents.backpressure.guard_disk' => $guard,
        'documents.backpressure.download_bytes' => $download, 'documents.backpressure.prepare_bytes' => $prepare]);
    DB::shouldReceive('selectOne')->never();
    expect(fn () => (new DocumentBackpressure)->snapshot())->toThrow(InvalidArgumentException::class);
})->with([[false, 10, 20], [true, 0, 0], [true, 1, 0], [true, 5, 5], [true, 6, 5]]);

test('байты и inode учитывают процент, абсолютный минимум, резервы и запас возобновления', function (): void {
    $budget = new DiskBudget(50, 20, 10, 30, 5, 2);
    expect($budget->reason(1000, 150, 100, 29, 20, 2, false))->toBeNull()
        ->and($budget->reason(1000, 149, 100, 29, 20, 2, false))->toBe('bytes')
        ->and($budget->reason(1000, 150, 100, 28, 20, 2, false))->toBe('inodes')
        ->and($budget->reason(1000, 120, 100, 24, 20, 2, true))->toBeNull()
        ->and($budget->reason(1000, 0, 100, 0, 0, 0, true))->toBe('bytes')
        ->and($budget->reason(0, 0, 100, 24, 0, 0, true))->toBe('capacity_unknown')
        ->and(fn () => new DiskBudget(50, 20, 100, 30, 5, 2))->toThrow(InvalidArgumentException::class);
});

test('общий бюджет ограничивает возобновление и сохраняет место автоматике', function (): void {
    $snapshot = new AdmissionSnapshot('classified/1', 1000, 2000, 64, 256, 61, 0, 0, 100, 120,
        batchLimit: 4, initialOccupied: 2, initialDownloads: 2, manualDownloads: 1);
    expect($snapshot->initialLimit(4, true))->toBe(1)
        ->and($snapshot->initialLimit(4, false, true, false))->toBe(0)
        ->and($snapshot->initialLimit(4, false, true, true))->toBe(1)
        ->and($snapshot->initialLimit(2, false))->toBe(0)
        ->and($snapshot->grantLimit('prepare', 100, 0))->toBe(4);
    $snapshot = new AdmissionSnapshot('classified/1', 1000, 2000, 64, 256, 0, 0, 0, 100, 120, batchLimit: 4);
    expect($snapshot->initialLimit(4, false, true))->toBe(3)
        ->and($snapshot->initialLimit(4, true))->toBe(4);
});

test('пределы удержаний останавливают только автоматический первичный вход', function (string $reason): void {
    $snapshot = new AdmissionSnapshot('classified/1', 1000, 2000, 64, 256, 0, 0, 0, 100, 120, automaticStop: $reason);
    expect($snapshot->initialLimit(4, true))->toBe(0)
        ->and($snapshot->initialLimit(4, false))->toBe(4)
        ->and($snapshot->grantLimit('prepare', 2, 0))->toBe(2);
})->with(['operator_full', 'awaiting_full', 'automatic_disabled']);

test('быстро завершённые работы не открывают повторную выдачу в том же интервале', function (): void {
    $decision = new AdmissionSnapshot('classified/1', 1000, 2000, 64, 256, 0, 0, 0, 100, 120,
        batchLimit: 3, initialOccupied: 1, recentGrants: 3);
    expect($decision->initialLimit(4, true))->toBe(0)
        ->and($decision->initialLimit(4, false))->toBe(0)
        ->and($decision->grantLimit('prepare', 4, 0))->toBe(3);
});

test('потеря учёта домена останавливает обе входные полосы, разгрузка разрешена', function (): void {
    config(['documents.prepare.raster_batch_bytes' => 1, 'documents.backpressure.guard_disk' => true, 'documents.backpressure.download_bytes' => 100,
        'documents.backpressure.prepare_bytes' => 120]);
    foreach (['min_free_bytes', 'min_free_inodes', 'min_free_percent', 'resume_bytes', 'resume_inodes', 'reservation_inodes'] as $setting) {
        config(['documents.backpressure.'.$setting => 1]);
    }
    DB::shouldReceive('selectOne')->once()->andReturn((object) ['db_ms' => 1000, 'unpaused' => true, 'provisioned' => 0, 'bytes' => 0, 'prepared' => 0, 'downloaded' => 0]);
    $decision = (new DocumentBackpressure)->snapshot();
    expect($decision->reason('download'))->toBe('capacity_unknown')
        ->and($decision->reason('prepare'))->toBe('capacity_unknown')
        ->and($decision->grantLimit('publication', 1, 0))->toBe(1);
});

test('измерение общего тома учитывает оба диска и не допускает неизвестный импорт', function (): void {
    config(['documents.backpressure.volumes' => ['local' => sys_get_temp_dir(), 's3' => sys_get_temp_dir()],
        'documents.download.disk' => 's3', 'documents.prepare.disk' => 's3',
        'documents.download.temporary_disk' => 'local', 'documents.prepare.temporary_disk' => 'local']);
    $budget = new DiskBudget(1, 1, 1, 1, 1, 1);
    expect($budget->check('{"local":[1,1],"s3":[1,1]}'))->toBe(['download' => null, 'prepare' => null])
        ->and($budget->check('{"remote":[1,1]}')['prepare'])->toBe('capacity_unknown')
        ->and($budget->check('{"local":[2,1],"s3":[-1,1]}')['download'])->toBe('capacity_unknown')
        ->and($budget->check('{"local":[9223372036854775807,1],"s3":[1,1]}')['download'])->toBe('capacity_unknown')
        ->and($budget->check('{"local":[9223372036854775807,1]}')['download'])->toBe('bytes');
});

test('идентификатор снимка учитывает интервал feed и изменение давления', function (): void {
    $make = fn (int $at, int $depth) => new AdmissionSnapshot('classified/1', $at, 2000, 64, 256, $depth, 0, 0, 100, 120);
    expect($make(2000, 1)->id)->toBe($make(3999, 1)->id)
        ->and($make(2000, 1)->id)->not->toBe($make(4000, 1)->id)
        ->and($make(2000, 1)->id)->not->toBe($make(2000, 2)->id);
});

test('после возобновления учитываются живые слоты и лимиты обоих пулов', function (): void {
    config(['documents.backpressure.classified' => true, 'documents.backpressure.guard_disk' => true,
        'documents.backpressure.max_downloaded' => 64, 'documents.backpressure.max_prepared' => 256,
        'documents.backpressure.download_bytes' => 1000, 'documents.backpressure.prepare_bytes' => 1200,
        'documents.backpressure.operator_count' => 300, 'documents.backpressure.operator_bytes' => 500,
        'documents.backpressure.awaiting_count' => 10, 'documents.backpressure.awaiting_bytes' => 100,
        'documents.backpressure.volumes' => ['local' => sys_get_temp_dir(), 's3' => sys_get_temp_dir()],
        'documents.prepare.raster_batch_bytes' => 1]);
    foreach (['min_free_bytes', 'min_free_inodes', 'min_free_percent', 'resume_bytes', 'resume_inodes', 'reservation_inodes'] as $setting) {
        config(['documents.backpressure.'.$setting => 1]);
    }
    $base = ['db_ms' => 1234, 'downloaded' => 60, 'prepared' => 1, 'operators' => 256, 'operator_bytes' => 256,
        'awaiting' => 1, 'awaiting_bytes' => 1, 'enabled' => true, 'unpaused' => true,
        'batch_limit' => 4, 'occupied' => 3, 'initial_downloads' => 2, 'manual_downloads' => 1, 'initial_preparing' => 1,
        'manual_turn' => true, 'recent_grants' => 2, 'bytes' => 500, 'charges' => '{}', 'provisioned' => 2];
    DB::shouldReceive('selectOne')->times(5)->andReturn((object) $base,
        (object) array_replace($base, ['operator_bytes' => 500]),
        (object) array_replace($base, ['awaiting' => 10]),
        (object) array_replace($base, ['unpaused' => false]),
        (object) array_replace($base, ['unpaused' => false]));
    $pressure = new DocumentBackpressure;
    $first = $pressure->snapshot(4);
    expect($first->initialLimit(4, true))->toBe(1)
        ->and($first->grantLimit('prepare', 10, 0))->toBe(4)
        ->and($pressure->snapshot(4)->automaticStop)->toBe('operator_full')
        ->and($pressure->snapshot(4)->automaticStop)->toBe('awaiting_full')
        ->and($pressure->snapshot(4)->initialLimit(4, true))->toBe(0)
        ->and($pressure->snapshot(4)->initialLimit(4, false))->toBe(0);
});

test('два читателя используют снимок feed до смены интервала, под блокировкой учитывается новый остаток', function (): void {
    config(['documents.backpressure.classified' => true, 'documents.backpressure.guard_disk' => true,
        'documents.backpressure.max_downloaded' => 64, 'documents.backpressure.max_prepared' => 256,
        'documents.backpressure.download_bytes' => 1000, 'documents.backpressure.prepare_bytes' => 1200,
        'documents.backpressure.volumes' => ['local' => sys_get_temp_dir(), 's3' => sys_get_temp_dir()],
        'documents.prepare.raster_batch_bytes' => 1, 'process.daemons.feed.tick_seconds' => 2, 'cache.default' => 'array']);
    foreach (['min_free_bytes', 'min_free_inodes', 'min_free_percent', 'resume_bytes', 'resume_inodes', 'reservation_inodes',
        'operator_bytes', 'operator_count', 'awaiting_bytes', 'awaiting_count'] as $setting) {
        config(['documents.backpressure.'.$setting => 1]);
    }
    $base = ['db_ms' => 2000, 'downloaded' => 61, 'prepared' => 1, 'enabled' => true,
        'unpaused' => true, 'batch_limit' => 4, 'occupied' => 3,
        'initial_downloads' => 1, 'initial_preparing' => 1, 'initial_screening' => 1,
        'manual_turn' => true, 'bytes' => 500, 'charges' => '{}', 'provisioned' => 2];
    DB::shouldReceive('transactionLevel')->times(4)->andReturn(0, 0, 1, 0);
    DB::shouldReceive('selectOne')->times(6)->andReturn(
        (object) ['db_ms' => 2000], (object) $base, (object) ['db_ms' => 3999],
        (object) array_replace($base, ['db_ms' => 3999, 'bytes' => 1000]),
        (object) ['db_ms' => 4000], (object) array_replace($base, ['db_ms' => 4000, 'prepared' => 256]));
    expect((new DocumentBackpressure)->current(4)->initialLimit(4, true))->toBe(1)
        ->and(DocumentWorkRepository::initialSourceStages(4))->toBe(['download', 'prepare', 'screening'])
        ->and((new DocumentBackpressure)->current()->reason('download'))->toBe('bytes')
        ->and((new DocumentBackpressure)->current()->reason('download'))->toBe('prepared');
});

test('запас для будущих prepare переходит в реальные резервы, общий том суммирует spool и выход', function (): void {
    config(['documents.prepare.disk' => 'local', 'documents.prepare.temporary_disk' => 'local',
        'documents.prepare.raster_batch_bytes' => 100, 'ai.prepare.archive.max_total_mb' => 500]);
    DB::shouldReceive('selectOne')->twice()->andReturn((object) ['resume_sources' => '[200000000,1000]'],
        (object) ['resume_sources' => null]);
    $estimate = fn () => ResumeBudget::forPending(
        LedgerRow::one('SELECT 1') ?? throw new LogicException('Missing resume fixture.'));
    $workspace = 800000000 + 600 * 1048576 + 100;
    expect($estimate())->toBe(['local' => [$workspace + 1073741824 + 4 * 8388608 + 2048, 6]])
        ->and($estimate())->toBe([]);
    $budget = new DiskBudget(50, 20, 10, 30, 5, 2);
    expect($budget->reason(1000, 160, 100, 50, 20, 2, false, 41, 3))->toBe('bytes')
        ->and($budget->reason(1000, 160, 100, 29, 20, 2, false, 40, 3))->toBe('inodes')
        ->and($budget->reason(1000, 160, 100, 30, 20, 2, false, 40, 3))->toBeNull()
        ->and($budget->reason(1000, 160, 100, 30, 60, 5, true))->toBeNull();
});

test('теневое сравнение пишет только агрегаты и не заменяет действующее решение', function (): void {
    config(['documents.backpressure.max_prepared' => 1, 'documents.backpressure.shadow' => true]);
    DB::shouldReceive('selectOne')->twice()->andReturn(
        (object) ['db_ms' => 1000, 'downloaded' => 0, 'prepared' => 0, 'legacy_prepared' => 256, 'batch_limit' => 4,
            'operators' => 255, 'awaiting' => 1, 'enabled' => true, 'unpaused' => true, 'unknown_codes' => 0],
        (object) ['db_ms' => 1001, 'unpaused' => true, 'downloaded' => 0, 'prepared' => 1]);
    Log::shouldReceive('info')->once()->with('documents.admission.shadow',
        Mockery::on(fn (array $record) => $record['legacy_prepared'] === 256 && $record['active'] === 0
            && $record['operator'] === 255 && $record['awaiting_resume'] === 1));
    $pressure = new DocumentBackpressure;
    $pressure->observe();
    expect($pressure->paused('download'))->toBeTrue();
});

test('буфер следующих стадий не расширяет общую партию и не обходит защиту диска', function (): void {
    $make = fn (int $occupied, int $downloading, int $recent, ?string $stop = null) => new AdmissionSnapshot(
        'classified/1', 1000, 2000, 64, 256, 0, 0, 0, 100, 120, diskStop: $stop, batchLimit: 4,
        initialOccupied: $occupied, initialDownloads: $downloading, recentGrants: $recent,
    );
    expect($make(12, 0, 0)->initialLimit(16, true))->toBe(4)
        ->and($make(12, 0, 0)->initialLimit(16, false, true))->toBe(3)
        ->and($make(12, 3, 0)->initialLimit(16, true))->toBe(1)
        ->and($make(12, 0, 4)->initialLimit(16, true))->toBe(0)
        ->and($make(16, 0, 0)->initialLimit(16, true))->toBe(0)
        ->and($make(12, 0, 0, 'bytes')->initialLimit(16, true))->toBe(0);
});
