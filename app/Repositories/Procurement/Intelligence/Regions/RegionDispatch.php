<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Regions;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Screening\PrepareRoutingMetrics;
use App\Dto\Procurement\Ai\Screening\ScreeningComplexitySignals;
use App\Dto\Procurement\Ai\Screening\ScreeningDecision;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisRunRole;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\EstimatedPositionsBucket;
use App\Enums\Procurement\Ai\EstimateSubtype;
use App\Enums\Procurement\Ai\ScreeningComplexityTier;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\AnalysisRunReadRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\ControLlm\Providers\AnalysisContextFactory;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRecipeFactory;
use App\Services\Procurement\Intelligence\Regions\RegionEstimates;
use App\Services\Procurement\Screening\ScreeningPolicy;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use Illuminate\Support\Facades\DB;

/** Под блокировками скрининга. Общий указатель версии принадлежит родителю. */
final readonly class RegionDispatch
{
    public function __construct(
        private RegionPlanRepository $plans,
        private AnalysisRepository $analyses,
        private AnalysisRunReadRepository $reader,
        private AnalysisRequestRepository $mapping,
        private ScreeningPolicy $policy,
    ) {}

    /**
     * @return array{bool,list<DocumentExtractionInput|PublicationInput>}
     */
    public function schedule(AnalysisRunSnapshot $parent, AiDocumentType $primary, ScreeningDecision $decision): array
    {
        CallerTransaction::require('Region analysis planning');
        if ($parent->runRole !== AnalysisRunRole::Default) {
            return [false, []];
        }
        $regions = $this->plans->forVersion($parent->documentVersionId, $parent->representationHash->hex);
        if ($regions === []) {
            return [false, []];
        }
        $owner = LedgerRow::one('SELECT d.id, d.procurement_id FROM prc_document_versions v
            JOIN prc_documents d ON d.id=v.document_id WHERE v.id=? AND v.current_analysis_run_id=?
                AND d.current_version_id=v.id AND d.removed_at IS NULL AND v.analysis_generation=?',
            [$parent->documentVersionId, $parent->id->value, $parent->expectedAnalysisGeneration])
            ?? throw new \LogicException('Region owner changed.');
        $available = config()->integer('llm.max_concurrent_candidates_per_document', 5)
            - $this->reader->activeCandidates($parent->documentVersionId)->count();
        $inputs = [];
        $id = $parent->id->value;
        $regional = false;
        $estimates = app(RegionEstimateBatch::class);
        $first = array_find($regions, static fn (array $r) => $r['analyzer'] === 'estimate');
        $batch = $first !== null ? $estimates->available($parent) : null;
        if ($primary === AiDocumentType::Estimate && $first !== null && $batch !== null && $decision->disposition === ScreeningDisposition::Extract) {
            $regional = true;
            if (! $this->plans->isBound($first['id'], $id)) {
                $estimates->pin($parent, $batch);
                $inputs[] = new PublicationInput($parent->id, $parent->recipe->hash, $parent->generation);
            }
        }
        foreach ($regions as $region) {
            $type = AiDocumentType::tryFrom($region['analyzer']);
            // Даже при исчерпании лимита не отправляйте вместо области весь файл.
            if ($type === $primary && in_array($type, [AiDocumentType::TechSpec, AiDocumentType::ContractDraft], true)) {
                $regional = true;
            }
            $key = $region['id'];
            if ($this->plans->isBound($key, $id)) {
                if ($type === $primary && $this->plans->hasChild($key, $id)) {
                    $regional = true;
                }

                continue;
            }
            $priced = $type === AiDocumentType::Estimate && $batch !== null && $type !== $primary;
            if ($type === AiDocumentType::Estimate && ! $priced) {
                // Одна партия смет с собственным ADR 0011 планом, общие строки не финансируются дважды.
                if ($type === $primary && $decision->disposition === ScreeningDisposition::Extract) {
                    $this->plans->bind($key, $id, $id);
                } else {
                    $this->plans->skip($key, $id, 'estimate_review');
                }

                continue;
            }
            if (! $priced && $type !== AiDocumentType::TechSpec && $type !== AiDocumentType::ContractDraft) {
                $this->plans->skip($key, $id, 'unsupported_role');

                continue;
            }
            if ($available <= 0 || $region['input_bytes'] > 262144) {
                $this->plans->skip($key, $id, $available <= 0 ? 'candidate_limit' : 'text_too_large');

                continue;
            }

            // Отдельное детерминированное решение по заголовку. Ответ модели родителя не изменяется.
            $screening = new ScreeningOutputV2($type, 1.0, 'Раздел по явному заголовку в IR', $priced ? EstimateCardinality::Single : EstimateCardinality::None,
                ['ir_region'], ScreeningComplexityTier::Low,
                new ScreeningComplexitySignals(false, false, false, false, false, EstimatedPositionsBucket::Small),
                $priced, ['ir_region_heading'], $priced ? EstimateSubtype::Other : null);
            $evaluation = $this->policy->evaluateForRun($parent, $screening, $owner->nullableInt('procurement_id'),
                $owner->int('id'), new PrepareRoutingMetrics(estimatedInputTokens: $region['input_bytes']), $region['input_bytes']);
            if ($evaluation['decision']->disposition !== ScreeningDisposition::Extract) {
                $this->plans->skip($key, $id, $evaluation['reason_code'] ?? $evaluation['decision']->reason->value);

                continue;
            }
            $recipe = $parent->recipe;
            if ($type === AiDocumentType::TechSpec) {
                $recipe = (new AnalysisRecipeFactory)->make($recipe->preparationHash, $recipe->llm, $recipe->coverage,
                    $recipe->currency, $recipe->locale, $recipe->screening, $recipe->analyzerVersion, includeTechSpec: true);
            }
            $child = new AnalysisRunSnapshot(
                ProcessUuid::derived("ir-region:$id:$key:".$region['input_hash']), $parent->documentVersionId,
                $parent->representationId, $parent->representationHash, $recipe, 1,
                $parent->expectedDocumentHeadGeneration, $parent->expectedAnalysisGeneration, 'ir-region:'.$region['input_hash'],
                runRole: AnalysisRunRole::Candidate, basisRunId: $parent->id);
            $this->analyses->startCandidateLocked($owner->int('id'), $child);
            $this->plans->bind($key, $id, $child->id->value);
            DB::update("UPDATE prc_analysis_runs SET screening_result=?::jsonb,screening_result_schema_version=2,
                screening_disposition='extract',complexity_tier='low',analysis_track=?
                WHERE id=? AND screening_result IS NULL", [CanonicalJson::encode($screening->toArray()), $priced ? RegionEstimates::VERSION : 'non_estimate', $child->id->value]);
            if ($priced) {
                $estimates->pin($child, $batch);
                $inputs[] = new PublicationInput($child->id, $recipe->hash, $child->generation);
                $available--;

                continue;
            }
            if ($evaluation['resolved_target'] instanceof ResolvedExecutionTarget) {
                $this->mapping->storeExtractionContext($child->id, AnalysisContextFactory::fromTarget($evaluation['resolved_target']));
            }
            $inputs[] = new DocumentExtractionInput($child->id, $recipe->hash);
            $available--;
        }

        return [$regional, $inputs];
    }
}
