<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Services\Procurement\Document\Retention\DocumentBlobEviction;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Screening\ScreeningHandler;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Foundation\Testing\DatabaseTransactionsManager as TestingTransactionsManager;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\ScreeningRuntimeFixtures;

pest()->group('analysis-execution', 'document-processing');

test('очистка после screening видит commit и снятые аренды, сбой не переоткрывает работу', function (bool $estimate, bool $earlyCallback): void {
    [$work, $lease, $window, $period] = ScreeningRuntimeFixtures::work();
    expect(DB::transactionLevel())->toBe(0);
    DB::connection()->setTransactionManager($earlyCallback
        ? new TestingTransactionsManager([DB::connection()->getName()])
        : new DatabaseTransactionsManager);
    $spy = new class
    {
        public array $attempts = [];

        public function afterScreening(int $versionId): void
        {
            $this->attempts[] = [
                $versionId,
                DB::transactionLevel(),
                DB::table('prc_process_work')->where('stage', 'screening')->soleValue('state'),
                DB::table('prc_process_reservations')->count(),
                DB::table('prc_ai_analyses')->where('document_version_id', $versionId)->soleValue('status'),
            ];
            throw new RuntimeException('fixture storage unavailable');
        }
    };
    app()->instance(DocumentBlobEviction::class, $spy);
    $raw = ScreeningRuntimeFixtures::raw();
    if (! $estimate) {
        $raw = json_encode(array_replace(json_decode($raw, true, flags: JSON_THROW_ON_ERROR), [
            'document_type' => 'protocol', 'summary' => 'Протокол', 'estimate_cardinality' => 'none',
            'is_estimate_candidate' => false, 'detected_signals' => [], 'estimate_subtype' => null,
            'estimate_form_variant' => null, 'tax_regime' => null, 'recommended_track' => 'non_estimate',
        ]), JSON_THROW_ON_ERROR);
    }
    ScreeningRuntimeFixtures::capture($lease, $window, $period, $raw);
    $run = $window->run;
    $input = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);
    $handler = app(ScreeningHandler::class);
    $finalizer = app(WorkFinalizer::class);
    $finalizer->finish($lease, $handler->execute($input, app(ExecutionContextFactory::class)->open($lease)));
    $lease = FinalizeFixtures::running($work);
    $outcome = $handler->execute($input, app(ExecutionContextFactory::class)->open($lease));
    expect($spy->attempts)->toBe([]);

    DB::beginTransaction();
    try {
        expect($finalizer->finish($lease, $outcome)->state?->value)->toBe('succeeded')
            ->and($spy->attempts)->toBe([]);
    } finally {
        DB::rollBack();
    }
    expect($spy->attempts)->toBe([])
        ->and(ExecutionFixtures::work($work)->state)->toBe('running')
        ->and($finalizer->finish($lease, $outcome)->state?->value)->toBe('succeeded')
        ->and($finalizer->finish($lease, $outcome)->status->value)->toBe('lost_ownership')
        ->and($spy->attempts)->toBe($estimate || $earlyCallback ? [] : [[$run->documentVersionId, 0, 'succeeded', 0, 'succeeded']])
        ->and(DB::table('llm_provider_calls')->count())->toBe(1)
        ->and(ExecutionFixtures::work($work)->state)->toBe('succeeded');
})->with([
    'протокол' => [false, false],
    'смета' => [true, false],
    'ранний callback тестового менеджера' => [false, true],
]);
