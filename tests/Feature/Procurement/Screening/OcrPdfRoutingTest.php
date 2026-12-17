<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Screening\ScreeningHandler;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use Database\Seeders\LlmCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\PageRuntimeFixtures;
use Tests\Support\ProcessCore\ScreeningRuntimeFixtures;

test('после discovery деградировавший PDF блокируется без повторов и частично сохранённых окон, если цель не поддерживает vision', function (): void {
    [$work, $lease, $run, $period] = PageRuntimeFixtures::work();
    (new LlmCatalogSeeder)->run();
    $account = LlmAccount::query()->create([
        'provider_id' => Provider::query()->where('code', 'gemini')->sole()->id,
        'execution_via' => 'direct_api',
        'label' => 'text-only',
        'budget_account_id' => 'text-only',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'status' => 'active',
        'credit_deposited_micros' => 50_000_000,
    ]);
    app(FinancialReservationRepository::class)->configureAccount($account->budget_account_id, 'USD', 1, null, 'fixture', 'Извлечение без vision');
    ExecutionTarget::query()->create([
        'account_id' => $account->id,
        'model_id' => LlmModel::query()->where('model_key', 'gemini-4-neon')->sole()->id,
        'remote_model_id' => 'gemini-4-neon',
        'quota_group' => 'gemini_default',
        'allowed_efforts' => ['low', 'medium', 'high', 'xhigh'],
        'default_effort' => 'high',
        'capabilities_override' => ['raw_pdf_vision' => false],
        'availability' => 'ready',
        'priority' => 1,
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);

    $input = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);
    $finalizer = app(WorkFinalizer::class);
    $contexts = app(ExecutionContextFactory::class);
    $handler = app(ScreeningHandler::class);
    $screening = str_replace('"ocr_degraded":false', '"ocr_degraded":true', ScreeningRuntimeFixtures::raw());
    PageRuntimeFixtures::capture($lease, $run, $period, $screening);
    $finalizer->finish($lease, $handler->execute($input, $contexts->open($lease)));

    $lease = FinalizeFixtures::running($work);
    $discovery = json_encode([
        'pages' => array_map(static fn (int $p): array => ['page_index' => $p, 'estimate_ordinal' => 1], range(0, 3)),
        'ambiguous_pages' => [],
    ], JSON_THROW_ON_ERROR);
    PageRuntimeFixtures::capture($lease, $run, $period, $discovery, new PageRange(0, 4));
    $finalizer->finish($lease, $handler->execute($input, $contexts->open($lease)));

    $lease = FinalizeFixtures::running($work);
    $finish = $finalizer->finish($lease, $handler->execute($input, $contexts->open($lease)));
    $row = DB::table('prc_process_work')->where('id', $work->value->value);
    expect($finish->state)->toBe(WorkState::Blocked)
        ->and($row->value('reason_code'))->toBe(BlockedReason::PdfExtractionRouteUnavailable->value)
        ->and($row->value('due_at'))->toBeNull()
        ->and(DB::table('prc_process_work')->where('stage', 'extraction')->count())->toBe(0)
        ->and(DB::table('prc_analysis_windows')->count())->toBe(0);
    Http::assertNothingSent();
});
