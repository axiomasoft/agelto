<?php

declare(strict_types=1);

use App\Dto\Procurement\Parsing\Extraction\DriftSignal;
use App\Dto\Procurement\Parsing\Primitives\ColumnMappingRule;
use App\Dto\Procurement\Parsing\Primitives\EventClassificationRule;
use App\Dto\Procurement\Parsing\Primitives\RegexPattern;
use App\Dto\Procurement\Parsing\Primitives\SelectorChain;
use App\Dto\Procurement\Parsing\Rules\EventJournalRule;
use App\Dto\Procurement\Parsing\Rules\ListingColumnsRule;
use App\Enums\Procurement\Parsing\DriftSeverity;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\ProcurementEventType;
use App\Services\Procurement\Parsing\Validation\SafeRegex;
use App\Services\Procurement\Platform\Contracts\DomExtractor;
use App\Services\Procurement\Platform\Contracts\DriftCollector;
use App\Services\Procurement\Platform\Contracts\EventTableExtractor;
use App\Services\Procurement\Platform\Contracts\TabularSummaryMapper;
use Illuminate\Support\Facades\Log;

// A rule regex can hit the subject or PCRE limit on one value. Such a value counts as a miss:
// the row or journal line is skipped, the rest of the page is still parsed, and a warning
// with a stable code makes a rule that keeps hitting the limit visible.

test('regex по слишком длинному значению считается промахом и пишет предупреждение', function (): void {
    Log::spy();
    $matches = ['stale'];

    $matched = SafeRegex::matchOrMiss(new RegexPattern('/(\d+)/u'), str_repeat('1', 65_537), $matches);

    expect($matched)->toBeFalse()->and($matches)->toBe([]);
    Log::shouldHaveReceived('warning')->withArgs(
        static fn (string $message, array $context): bool => $message === 'parsing.regex_skipped'
            && $context['subject_bytes'] === 65_537,
    )->once();
});

test('одна аномальная ячейка листинга пропускает только свою строку', function (): void {
    Log::spy();
    $rule = new ListingColumnsRule(columns: [
        new ColumnMappingRule(targetField: 'external_id', headerAliases: ['Номер'], required: true,
            valueRegex: new RegexPattern('/(\d+)/u')),
        new ColumnMappingRule(targetField: 'title', headerAliases: ['Наименование'], required: true),
    ]);

    $mapped = app(TabularSummaryMapper::class)->map(['Номер', 'Наименование'], [
        ['№ 0001', 'Первая'],
        [str_repeat('9', 70_000), 'Сломанная'],
        ['№ 0003', 'Третья'],
    ], $rule);

    expect(array_column($mapped['items'], 'external_id'))->toBe(['0001', '0003'])
        ->and($mapped['summary']->skippedRows)->toBe(1);
});

test('одна аномальная строка журнала остаётся без типа, остальные классифицируются', function (): void {
    Log::spy();
    $dom = app(DomExtractor::class);
    $long = 'Размещено '.str_repeat('x', 70_000);
    $xpath = $dom->loadHtml('<table><tr class="r"><td class="d">Размещено извещение</td></tr>'
        .'<tr class="r"><td class="d">'.$long.'</td></tr>'
        .'<tr class="r"><td class="d">Опубликован протокол</td></tr></table>');

    $events = app(EventTableExtractor::class)->extract($xpath, new EventJournalRule(
        rowSelectors: SelectorChain::fromArray(['.r']),
        descriptionSelectors: SelectorChain::fromArray(['.d']),
        classifications: [
            new EventClassificationRule(ProcurementEventType::RevisionPublished, [], new RegexPattern('/^Размещено\s+извещение/u'), 10),
            new EventClassificationRule(ProcurementEventType::ProtocolPublished, ['протокол'], null, 5),
        ],
    ));

    expect(array_column($events, 'event_type'))->toBe([
        ProcurementEventType::RevisionPublished->value,
        null,
        ProcurementEventType::ProtocolPublished->value,
    ]);
});

test('дрейф вёрстки попадает в журнал один раз на разбор, critical — уровнем error', function (): void {
    Log::spy();
    $drift = app(DriftCollector::class);
    $drift->clear();

    $drift->record(new DriftSignal('documents_container_missing', StageCode::Detail, '.docs'));
    $drift->record(new DriftSignal('documents_container_missing', StageCode::Detail, '.docs'));
    $drift->record(new DriftSignal('event_journal_table_missing', StageCode::Detail, 'table#event', severity: DriftSeverity::Critical));

    expect($drift->signals())->toHaveCount(2)->and($drift->hasCritical())->toBeTrue();
    Log::shouldHaveReceived('warning')->withArgs(
        static fn (string $message, array $context): bool => $message === 'parsing.drift_detected'
            && $context['signal_code'] === 'documents_container_missing' && $context['severity'] === 'warning',
    )->once();
    Log::shouldHaveReceived('error')->withArgs(
        static fn (string $message, array $context): bool => $message === 'parsing.drift_detected'
            && $context['signal_code'] === 'event_journal_table_missing',
    )->once();
});
