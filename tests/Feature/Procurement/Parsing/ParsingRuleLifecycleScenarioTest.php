<?php

declare(strict_types=1);

use App\Enums\Procurement\Parsing\ParsingRuleActorType;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Exceptions\Procurement\Parsing\InvalidParsingRuleSet;
use App\Exceptions\Procurement\Parsing\ParsingRuleSetDisabled;
use App\Models\Procurement\Parsing\ParsingRuleEvent;
use App\Models\Procurement\Parsing\ParsingRuleVersion;
use App\Models\Procurement\Platform\Platform;
use App\Repositories\Procurement\Parsing\ParsingRuleStoreRepository;
use App\Services\Procurement\Parsing\ParsingRuleManager;
use App\Services\Procurement\Parsing\ParsingRuleSetResolver;

/** @return array<string, mixed> */
function lifecycleListingRules(string $alias = 'Номер'): array
{
    return [
        'format' => 'csv',
        'transport' => ['method' => 'GET', 'page_param' => 'page', 'page_size_param' => 'size', 'default_page_size' => 50],
        'date_parsing' => ['formats' => ['d.m.Y'], 'timezone' => 'Europe/Moscow'],
        'csv_dialect' => ['delimiter' => ';', 'enclosure' => '"', 'escape' => '\\', 'encoding' => 'UTF-8',
            'strip_bom' => true, 'skip_empty_rows' => true, 'header_row_index' => 0],
        'columns' => ['columns' => [['target_field' => 'external_id', 'header_aliases' => [$alias], 'required' => true]]],
        'detail_url_template' => 'https://example.test/card?regNumber={regNumber}',
    ];
}

// One rule set goes through its whole operating life with the same long-lived resolver, as a
// worker would see it: first publish, a repeated import, a change, a bad import, a rollback,
// an operator switch-off and switch-on. Every step must leave exactly one coherent active
// version and the resolver must pick it up without a restart.
test('правила проходят публикацию, повтор, правку, ошибку, откат и отключение без рестарта', function (): void {
    $platform = Platform::factory()->create();
    $manager = app(ParsingRuleManager::class);
    $store = app(ParsingRuleStoreRepository::class);
    $resolver = app(ParsingRuleSetResolver::class);
    $resolver->clearCache();
    $publish = fn (array $rules, string $summary): ParsingRuleVersion => $manager->publish(
        $platform->id, StageCode::Listing, $rules, $summary, ParsingRuleActorType::Cli);
    $active = fn (): ?int => $resolver->resolve($platform, StageCode::Listing)?->ruleVersionId;

    $v1 = $publish(lifecycleListingRules(), 'первая публикация');
    expect($active())->toBe($v1->id);

    // A seeder or import re-run with unchanged rules is a no-op: no version, no events.
    $events = ParsingRuleEvent::query()->count();
    $again = $publish(lifecycleListingRules(), 'повторный импорт');
    expect($again->id)->toBe($v1->id)
        ->and(ParsingRuleVersion::query()->where('rule_set_id', $v1->rule_set_id)->count())->toBe(1)
        ->and(ParsingRuleEvent::query()->count())->toBe($events);

    $v2 = $publish(lifecycleListingRules('Номер закупки'), 'новый заголовок');
    expect($v2->version)->toBe(2)->and($active())->toBe($v2->id)
        ->and($v1->fresh()?->status->value)->toBe('superseded');

    // An invalid import fails before touching the database: v2 stays active.
    expect(fn () => $publish(['format' => 'csv'], 'сломанный импорт'))->toThrow(InvalidParsingRuleSet::class);
    expect($active())->toBe($v2->id)
        ->and(ParsingRuleVersion::query()->where('rule_set_id', $v1->rule_set_id)->count())->toBe(2);

    $rollback = $manager->rollback($v1->rule_set_id, $v1->id, ParsingRuleActorType::User, null, 'вернуть v1');
    expect($active())->toBe($rollback->id)->and($rollback->rules_hash)->toBe($v1->rules_hash);

    // Re-publishing the rules the rollback restored is still recognised as already active.
    expect($publish(lifecycleListingRules(), 'повтор после отката')->id)->toBe($rollback->id);

    $store->setEnabled($v1->rule_set_id, false, ParsingRuleActorType::User, null, 'стоп');
    expect($active)->toThrow(ParsingRuleSetDisabled::class);
    $store->setEnabled($v1->rule_set_id, true, ParsingRuleActorType::User, null, 'старт');
    expect($active())->toBe($rollback->id)
        ->and(ParsingRuleVersion::query()->where('rule_set_id', $v1->rule_set_id)->where('status', 'active')->count())->toBe(1);
});
