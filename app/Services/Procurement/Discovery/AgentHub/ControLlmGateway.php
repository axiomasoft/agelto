<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\AgentHub;

use App\Enums\Llm\BuiltinProvider;
use App\Enums\Procurement\Discovery\CallOutcome;
use App\Enums\Procurement\Discovery\JobState;
use App\Services\Procurement\Analyzers\Estimate\Eval\StandaloneLlmCallRunner;
use App\Services\Procurement\ControLlm\Providers\AnalysisContextFactory;
use App\Services\Procurement\Discovery\Execution\Admission;
use App\Services\Procurement\Discovery\Execution\Receipt;
use App\Services\Procurement\Discovery\Text;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use DomainException;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use Throwable;

final class ControLlmGateway implements Gateway
{
    public function generate(string $target, string $key, string $payload): Receipt
    {
        if (app()->runningUnitTests() || defined('PHPUNIT_COMPOSER_INSTALL') || ! app()->environment('local') || ! app()->runningInConsole() ||
            config('discovery.agenthub_target') !== $target || DB::transactionLevel() !== 0) {
            throw new DomainException('live_transport_forbidden');
        }
        $admission = new Admission;
        $admission->check();
        $task = DiscoveryTask::task();
        $rules = Text::hash([$target, $task->prompt->hash, $task->schema->hash]);
        $replay = Uuid::uuid5(Uuid::NAMESPACE_URL, 'document_discovery/'.$key)->toString();
        try {
            $resolved = app(SmartTargetResolver::class)->resolve(new TargetSelectionRequest(
                docType: 'any', purpose: DiscoveryTask::PURPOSE, isBackgroundRun: true,
                estimatedInputTokens: strlen($payload) + strlen($task->prompt->content) + strlen($task->schema->json),
                estimatedOutputTokens: 16384,
                excludedTargetIds: array_values(ExecutionTarget::query()->where('id', '<>', $target)->get(['id'])->map(fn (ExecutionTarget $t): string => $t->id)->all()),
            ));
            if (! $resolved instanceof ResolvedExecutionTarget || $resolved->target->id !== $target ||
                $resolved->account->provider->driver !== BuiltinProvider::AgentHub->value || ! in_array($resolved->inputMode, ['text', 'windowed_structured'], true)) {
                throw new DomainException('agenthub_target_unavailable');
            }
            $context = AnalysisContextFactory::withOptions(AnalysisContextFactory::fromTarget($resolved), [
                'agenthub_priority' => -100, 'attached_schema_name' => 'document_discovery_v1',
            ]);
            $admission->check();
            $reserved = DB::table('discovery.calls as c')->join('discovery.jobs as j', 'j.id', 'c.job_id')
                ->where('c.request_key', $key)->where('c.payload_hash', hash('sha256', $payload))
                ->where('c.target', 'agenthub/'.$target)->where('c.outcome', CallOutcome::Reserved->value)
                ->whereRaw("c.usage->>'dispatch_started_at' IS NOT NULL")
                ->where('j.state', JobState::AwaitingReceipt->value)->whereRaw('j.lease_until>clock_timestamp()')
                ->whereRaw('j.policy_revision=(SELECT revision FROM discovery.policy WHERE id=1)')->exists();
            if (! $reserved) {
                throw new DomainException('stale_reservation');
            }
            $response = app(StandaloneLlmCallRunner::class)->execute(
                $context, $resolved->pricing, $task, $rules, $payload, 'document_discovery:'.$key, $replay,
            );
        } catch (DomainException $error) {
            throw $error;
        } catch (Throwable) {
            // Do not leak provider response bodies or credentials to CLI logs.
            throw new DomainException('agenthub_receipt_unavailable');
        }
        $decoded = $response['decoded'];

        return new Receipt($key, $decoded->unexpectedContent || $decoded->finishReason !== 'STOP' ? '' : $decoded->modelJson,
            $response['prompt_tokens'], $response['completion_tokens'], 'controllm/'.$replay);
    }
}
