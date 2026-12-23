<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir\Vision;

use App\Enums\Llm\BuiltinProvider;
use App\Repositories\Procurement\Intelligence\Ir\RegionQueue;
use App\Services\Procurement\Analyzers\Estimate\Eval\StandaloneLlmCallRunner;
use App\Services\Procurement\ControLlm\Providers\AnalysisContextFactory;
use App\Services\Procurement\Discovery\Execution\Receipt;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Application\Validation\SemanticValidator;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\StructuredTask;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use DomainException;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use Spatie\LaravelData\Data;

final class AgentHubRegion extends Data
{
    /** @return callable(RegionReview,string):Receipt */
    public static function sender(): callable
    {
        $id = config('intel.ir.region_target');
        if (! app()->runningInConsole() || ! app()->environment('local') || app()->runningUnitTests() ||
            ! is_string($id) || ! Str::isUuid($id)) {
            throw new DomainException('region_transport_disabled');
        }

        return static function (RegionReview $region, string $payload) use ($id): Receipt {
            $task = self::task();
            $size = strlen($payload) + strlen($task->prompt->content) + strlen($task->schema->json);
            if ($size > 12288) {
                throw new DomainException('region_input_limit');
            }
            $resolved = app(SmartTargetResolver::class)->resolve(new TargetSelectionRequest(
                docType: 'any', purpose: 'document_region', isBackgroundRun: true,
                estimatedInputTokens: $size, estimatedOutputTokens: 2048,
                excludedTargetIds: array_values(ExecutionTarget::query()->where('id', '<>', $id)->get(['id'])->map(fn (ExecutionTarget $t): string => $t->id)->all()),
            ));
            if (! $resolved instanceof ResolvedExecutionTarget || $resolved->target->id !== $id ||
                $resolved->account->provider->driver !== BuiltinProvider::AgentHub->value ||
                ! in_array($resolved->inputMode, ['text', 'windowed_structured'], true)) {
                throw new DomainException('region_target_unavailable');
            }
            $context = AnalysisContextFactory::withOptions(AnalysisContextFactory::fromTarget($resolved), [
                'agenthub_priority' => -100, 'attached_schema_name' => 'document_region_v1', 'agenthub_preset' => 'structured-document-extractor',
            ]);
            if ($context->billingMode !== 'subscription_quota' || ($context->options['billing_mode'] ?? null) !== 'subscription_quota'
                || ! app(RegionQueue::class)->enabled()) {
                throw new DomainException('region_dispatch_forbidden');
            }
            $replay = Uuid::uuid5(Uuid::NAMESPACE_URL, 'document_region/'.$region->key)->toString();
            $rules = hash('sha256', $id.$task->prompt->hash.$task->schema->hash);
            $response = app(StandaloneLlmCallRunner::class)->execute(
                $context, $resolved->pricing, $task, $rules, $payload, 'document_region:'.$region->key, $replay,
            );
            $decoded = $response['decoded'];

            return new Receipt($region->key, $decoded->unexpectedContent || $decoded->finishReason !== 'STOP' ? '' : $decoded->modelJson,
                $response['prompt_tokens'], $response['completion_tokens'], 'controllm/'.$replay);
        };
    }

    /** @return StructuredTask<self> */
    public static function task(): StructuredTask
    {
        $prompt = RegionReview::PROMPT.' В words даны смещение и длина в байтах UTF-8, затем прямоугольник слова. Не додумывай отсутствующие значения.';

        return new StructuredTask(self::class, new PromptSnapshot($prompt, 1), 'document_region',
            new /** @implements SemanticValidator<AgentHubRegion> */ class implements SemanticValidator
            {
                public function errors(object $data): array
                {
                    // RegionResponse validates the raw response against its specific source region.
                    return [];
                }
            }, new CanonicalSchema(RegionResponse::schema()));
    }
}
