<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\PublicationCompleted;
use App\Dto\Procurement\Ai\Verification\SectionRepairTarget;
use App\Dto\Procurement\Process\Execution\WorkIdentity;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Ai\AssembledRepairRepository;
use App\Services\Procurement\Extraction\Publication\EstimatePublisher;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\PublicationRuntimeFixtures;

pest()->group('structured-extraction-contract', 'analysis-execution');

test('повтор согласованного плана возвращает ту же работу без отправки, публикации или нового резерва', function (): void {
    [, , $input, $window] = PublicationRuntimeFixtures::ready();
    $result = app(EstimatePublisher::class)->result($input);
    $repo = app(AssembledRepairRepository::class);
    $payload = ['attempt' => 1, 'targets' => [(new SectionRepairTarget('a', '1', ['2'], '100', '90', '10', [0]))->toArray()]];
    $plan = $repo::proposal($result, 'window:'.$window->id->value, 1, $payload);
    $review = new PublicationCompleted($result->runId, $result->recipeHash, $result->generation, $result->digest, $plan);
    $before = DB::table('llm_budget_reservations')->count();
    $first = DB::transaction(fn () => $repo->scheduleLocked($input, $review));
    $again = DB::transaction(fn () => $repo->scheduleLocked($input, $review));
    $final = new PublicationInput($input->analysisRunId, $input->recipeHash, $input->resultGeneration, $first->repairKey);
    $forged = new ExtractionWindowInput($window->run->id, $window->windowKey, $window->run->recipe->hash, ContentHash::of('other'));
    expect($first)->toBeInstanceOf(ExtractionWindowInput::class)
        ->and($first->repairKey)->toEqual(ContentHash::of($plan))
        ->and((new WorkIdentity($again))->key())->toEqual((new WorkIdentity($first))->key())
        ->and($repo->payload($first))->toEqual($payload)
        ->and(fn () => $repo->payload($forged))->toThrow(PublicationBlocked::class)
        ->and($repo->ready($input))->toBeFalse()
        ->and($repo->ready($final))->toBeFalse()
        ->and(DB::table('llm_budget_reservations')->count())->toBe($before)
        ->and(DB::table('prc_estimates')->count())->toBe(0)
        ->and(DB::table('prc_analysis_runs')->where('id', $window->run->id->value)->value('publication_status'))->toBe('unpublished');
});
