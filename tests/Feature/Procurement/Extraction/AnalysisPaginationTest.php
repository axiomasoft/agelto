<?php

declare(strict_types=1);

use App\Filament\Resources\Procurement\Ai\Analyses\AnalysisResource;
use App\Guards\Admin\Roles\OperatorRole;
use App\Models\Procurement\Ai\Analysis;
use App\Models\User;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;

test('пагинация анализов загружает ошибки только для выбранной страницы', function (): void {
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    $older = Analysis::factory()->create();
    $newer = Analysis::factory()->create();

    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $page = AnalysisResource::getEloquentQuery()->orderByDesc('id')->paginate(perPage: 1, page: 2);
        $queries = collect(DB::getQueryLog());
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($page->total())->toBe(2)
        ->and($page->items())->toHaveCount(1)
        ->and($page->items()[0]->getKey())->toBe($older->id)
        ->and($page->items()[0]->getAttributes())->toHaveKeys(['failed_work_id', 'llm_error_detail', 'has_unresolved_provider'])
        ->and($page->items()[0]->isDirty())->toBeFalse();

    $telemetry = $queries->filter(fn (array $entry): bool => str_contains($entry['query'], 'prc_process_work'))->sole();
    expect($telemetry['query'])->not->toContain('count(*)')
        ->and($telemetry['bindings'])->toContain($older->id)
        ->and($telemetry['bindings'])->not->toContain($newer->id);
});
