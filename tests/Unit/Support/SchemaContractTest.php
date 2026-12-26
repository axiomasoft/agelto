<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Core\WorkState;
use Tests\Support\ProcessCore\ContractFixtures;

test('состояния PHP совпадают с ENUM схемы и не включают события попытки', function () {
    $inventory = json_decode(file_get_contents(dirname(__DIR__, 3).'/tests/Support/ProcessCore/schema-inventory.json'), true, flags: JSON_THROW_ON_ERROR);
    $baselineColumns = array_column($inventory['baseline']['tables']['prc_process_work']['columns'], null, 'column_name');

    expect($inventory['baseline']['enums'])->toBe([])
        ->and($inventory['carriers']['prc_process_work']['columns']['state']['type'])->toBe('text')
        ->and($baselineColumns['state']['udt_name'])->toBe('text')
        ->and($baselineColumns['stage']['udt_name'])->toBe('text')
        ->and(array_column(WorkState::cases(), 'value'))->toBe($inventory['conventions']['work_states']);

    foreach (['partial', 'recovered', 'stale', 'duplicate_delivery'] as $event) {
        expect(fn () => WorkState::from($event))->toThrow(ValueError::class);
    }
})->group('ledger-authority');

test('полный enum стадий не активирует будущую схему или handlers', function () {
    $inventory = json_decode(file_get_contents(dirname(__DIR__, 3).'/tests/Support/ProcessCore/schema-inventory.json'), true, flags: JSON_THROW_ON_ERROR);
    $initial = array_column($inventory['staging'], null, 'at')['P1.6'];

    expect(array_column(StageCode::cases(), 'value'))
        ->toBe($inventory['conventions']['stages'])
        ->toBe(array_keys($inventory['subjects']))
        ->toBe(array_column($inventory['staging'], null, 'at')['P3.13']['supported']);
    expect($inventory['staging'][0]['supported'])->toBe([])
        ->and($inventory['staging'][0]['active'])->toBe([])
        ->and($initial['supported'])->toBe(['listing', 'detail', 'status_refresh', 'download'])
        ->and($initial['fixture_only'])->toBe($initial['supported'])
        ->and($initial['active'])->toBe([])
        ->and($inventory['baseline']['enums'])->toBe([]);

    foreach (['prc_process_work', 'prc_operation_intents', 'prc_process_reservations', 'prc_process_handler_holds'] as $table) {
        $columns = array_column($inventory['baseline']['tables'][$table]['columns'], null, 'column_name');
        expect($inventory['carriers'][$table]['columns']['stage']['type'])->toBe('text')
            ->and($columns['stage']['udt_name'])->toBe('text');
    }

    // activates the complete AI stage set on its canonical carriers; completes the final legacy cutover.
    expect($inventory['current_item'])->toBe('P3.17')
        ->and(array_column($inventory['staging'], null, 'at')['P3.13']['active'])->toBe(array_column(StageCode::cases(), 'value'));
    foreach ($inventory['carriers'] as $table => $carrier) {
        expect(array_key_exists($table, $inventory['baseline']['tables']))->toBe(in_array($carrier['create_at'], ['P1.6', 'P1.15', 'P2.1', 'P2.16', 'P2.18', 'P3.1', 'P3.8', 'P3.9', 'P3.12', 'P3.17'], true), $table);
    }
})->group('ledger-authority');

test('typed subject сохраняет реальную таблицу, тип PK и момент добавления FK', function (StageCode $stage, SubjectKind $kind, string $column, string $fkAt) {
    $inventory = json_decode(file_get_contents(dirname(__DIR__, 3).'/tests/Support/ProcessCore/schema-inventory.json'), true, flags: JSON_THROW_ON_ERROR);
    $subject = $inventory['subjects'][$stage->value];
    $owner = $inventory['carriers']['prc_process_work']['columns'][$column];
    $id = $subject['type'] === 'bigint' ? 42 : ContractFixtures::id();
    $key = new SubjectKey($kind, $id);

    expect($subject['column'])->toBe($column)
        ->and($subject['table'])->toBe($kind->value)
        ->and($subject['fk_at'])->toBe($fkAt)
        ->and($owner['type'])->toBe($subject['type'])
        ->and($owner['references']['table'])->toBe($kind->value)
        ->and($owner['references']['columns'])->toBe(['id'])
        ->and($owner['references']['at'])->toBe($fkAt)
        ->and($key->key())->toStartWith($kind->value.':');
})->with([
    'listing' => [StageCode::Listing, SubjectKind::CrawlBlock, 'crawl_block_id', 'P1.6'],
    'detail' => [StageCode::Detail, SubjectKind::Procurement, 'procurement_id', 'P1.6'],
    'status_refresh' => [StageCode::StatusRefresh, SubjectKind::Procurement, 'procurement_id', 'P1.6'],
    'download' => [StageCode::Download, SubjectKind::Document, 'document_id', 'P1.6'],
    'prepare' => [StageCode::Prepare, SubjectKind::DocumentVersion, 'document_version_id', 'P3.1'],
    'screening' => [StageCode::Screening, SubjectKind::DocumentVersion, 'document_version_id', 'P3.1'],
    'extraction' => [StageCode::Extraction, SubjectKind::AnalysisWindow, 'analysis_window_id', 'P3.8'],
    'publication' => [StageCode::Publication, SubjectKind::AnalysisRun, 'analysis_run_id', 'P3.8'],
])->group('ledger-authority');
