<?php

declare(strict_types=1);

use App\Models\Procurement\Ai\Analysis;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

test('database rejects a newly written active succeeded flat screening result', function (): void {
    $flat = ['confidence' => 0.9, 'description' => 'Прочий документ без сметы', 'tags' => ['Москва'],
        'page_count_estimate' => null, 'ignore_reason' => null, 'branch_reason' => 'unknown', 'extraction_dispatched' => false];
    $historical = Analysis::factory()->create(['document_type' => 'unknown', 'result' => $flat, 'superseded_at' => now()]);

    expect(fn () => DB::transaction(fn () => Analysis::factory()->create(['document_type' => 'unknown', 'result' => $flat])))
        ->toThrow(QueryException::class, 'prc_ai_analyses_screening_result_schema_check')
        ->and($historical->refresh()->result->toArray())->toEqual($flat);
});
