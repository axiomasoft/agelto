<?php

declare(strict_types=1);

use App\Enums\Procurement\Process\Core\StageCode;
use App\Models\Procurement\Parsing\ParsingRuleVersion;
use App\Models\Procurement\Platform\Platform;
use App\Services\Platforms\Eis\EisDefaultParsingRules;
use App\Services\Procurement\Parsing\ParsingRuleSetResolver;
use Database\Seeders\BaseSeeder;

test('базовый сид публикует активные правила парсинга ЕИС v1 и сохраняет их при повторном запуске', function (): void {
    $this->seed(BaseSeeder::class);

    $platform = Platform::query()->where('code', 'eis')->sole();
    $resolver = app(ParsingRuleSetResolver::class);
    $listing = $resolver->resolve($platform, StageCode::Listing, 'fz44');
    $detail = $resolver->resolve($platform, StageCode::Detail, 'fz44');

    $refresh = $resolver->resolve($platform, StageCode::StatusRefresh, 'fz44');

    expect($listing?->version)->toBe(1)
        ->and($listing?->schemaVersion)->toBe(1)
        ->and($listing?->rules->toArray())->toEqual(EisDefaultParsingRules::listing()->toArray())
        ->and($detail?->version)->toBe(1)
        ->and($detail?->schemaVersion)->toBe(1)
        ->and($detail?->rules->toArray())->toEqual(EisDefaultParsingRules::detail()->toArray())
        ->and($refresh?->ruleVersionId)->toBe($detail?->ruleVersionId);

    $this->seed(BaseSeeder::class);
    $resolver->clearCache();

    expect(ParsingRuleVersion::query()->count())->toBe(2)
        ->and($resolver->resolve($platform, StageCode::Listing, 'fz44')?->ruleVersionId)->toBe($listing?->ruleVersionId)
        ->and($resolver->resolve($platform, StageCode::Detail, 'fz44')?->ruleVersionId)->toBe($detail?->ruleVersionId);
});
