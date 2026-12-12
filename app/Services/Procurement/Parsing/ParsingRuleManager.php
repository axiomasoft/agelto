<?php

declare(strict_types=1);

namespace App\Services\Procurement\Parsing;

use App\Dto\Procurement\Parsing\Extraction\DriftSignal;
use App\Dto\Procurement\Parsing\Validation\RuleValidationResult;
use App\Dto\Procurement\Platform\Definition\PlatformDefinition;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Parsing\AutoHealMode;
use App\Enums\Procurement\Parsing\ParsingRuleActorType;
use App\Enums\Procurement\Parsing\ParsingRuleEventType;
use App\Enums\Procurement\Parsing\ParsingRuleSource;
use App\Enums\Procurement\Parsing\ParsingRuleVersionStatus;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Exceptions\Procurement\Parsing\InvalidParsingRuleSet;
use App\Exceptions\Procurement\Platform\InvalidPlatformDefinition;
use App\Models\Procurement\Parsing\ParsingRuleEvent;
use App\Models\Procurement\Parsing\ParsingRuleVersion;
use App\Repositories\Procurement\Network\SourceCatalogReadRepository;
use App\Repositories\Procurement\Parsing\ParsingRuleStoreRepository;
use App\Services\Procurement\Parsing\Validation\ParsingRuleValidator;
use App\Services\Procurement\Platform\PlatformRegistry;
use Illuminate\Support\Facades\DB;

/**
 * Фасад управления жизненным циклом версионированных правил парсинга.
 */
final class ParsingRuleManager
{
    public function __construct(
        private readonly ParsingRuleValidator $validator,
        private readonly ParsingRuleStoreRepository $store,
        private readonly ?PlatformRegistry $platformRegistry = null,
        private SourceCatalogReadRepository $platformReads = new SourceCatalogReadRepository,
    ) {}

    /**
     * @param  array<string, mixed>  $rules
     */
    public function validate(
        StageCode $stage,
        array $rules,
        int $schemaVersion = 1,
        ?PlatformDefinition $definition = null,
        ?int $platformId = null,
        ?string $platformCode = null,
    ): RuleValidationResult {
        $resolvedDefinition = $this->resolveDefinition($definition, $platformId, $platformCode);

        return $this->validator->validate($stage, $rules, $schemaVersion, $resolvedDefinition);
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    public function createDraft(
        int $platformId,
        StageCode $stage,
        array $rules,
        string $changeSummary,
        ?string $registryCode = null,
        string $scopeKey = 'default',
        int $schemaVersion = 1,
        ParsingRuleSource $source = ParsingRuleSource::Manual,
        ?int $createdBy = null,
        ParsingRuleActorType $actorType = ParsingRuleActorType::System,
        ?int $actorId = null,
        ?PlatformDefinition $definition = null,
        AutoHealMode $autoHealMode = AutoHealMode::Propose,
    ): ParsingRuleVersion {
        $candidate = $this->validatedCandidate($platformId, $stage, $rules, $schemaVersion, $definition);
        $ruleSet = $this->store->ensureRuleSet($platformId, $stage, $registryCode, $scopeKey, $autoHealMode);

        return $this->storeCandidate($ruleSet->id, $candidate, $source, $changeSummary,
            ParsingRuleVersionStatus::Draft, $createdBy, $actorType, $actorId);
    }

    /**
     * Validates, stores and activates the rules in one transaction, so a failed activation
     * never leaves a stray validated version behind. Publishing the rules that are already
     * active is a no-op that returns the active version: re-running a seeder or an import
     * must not create a new version and invalidate every resolver cache for nothing.
     *
     * @param  array<string, mixed>  $rules
     */
    public function publish(
        int $platformId,
        StageCode $stage,
        array $rules,
        string $changeSummary,
        ParsingRuleActorType $actorType = ParsingRuleActorType::System,
        ?int $actorId = null,
        ?string $registryCode = null,
        string $scopeKey = 'default',
        int $schemaVersion = 1,
        ParsingRuleSource $source = ParsingRuleSource::Manual,
        ?PlatformDefinition $definition = null,
        AutoHealMode $autoHealMode = AutoHealMode::Propose,
    ): ParsingRuleVersion {
        $candidate = $this->validatedCandidate($platformId, $stage, $rules, $schemaVersion, $definition);

        return DB::transaction(function () use ($platformId, $stage, $registryCode, $scopeKey, $autoHealMode, $candidate,
            $source, $changeSummary, $actorType, $actorId): ParsingRuleVersion {
            $ruleSet = $this->store->ensureRuleSet($platformId, $stage, $registryCode, $scopeKey, $autoHealMode);
            $active = $this->store->lockRuleSet($ruleSet->id)->activeVersion;
            if ($active !== null && $active->rules_hash === $candidate['hash']->hex) {
                return $active;
            }

            $version = $this->storeCandidate($ruleSet->id, $candidate, $source, $changeSummary,
                ParsingRuleVersionStatus::Validated, $actorId, $actorType, $actorId);

            return $this->store->activateVersion(
                ruleSetId: $ruleSet->id,
                versionId: $version->id,
                actorType: $actorType,
                actorId: $actorId,
                reason: $changeSummary,
            );
        });
    }

    public function activate(
        int $ruleSetId,
        int $versionId,
        ParsingRuleActorType $actorType,
        ?int $actorId,
        string $reason,
        bool $allowDraft = false,
    ): ParsingRuleVersion {
        return $this->store->activateVersion(
            ruleSetId: $ruleSetId,
            versionId: $versionId,
            actorType: $actorType,
            actorId: $actorId,
            reason: $reason,
            allowDraft: $allowDraft,
        );
    }

    public function rollback(
        int $ruleSetId,
        int $targetVersionId,
        ParsingRuleActorType $actorType,
        ?int $actorId,
        string $reason,
    ): ParsingRuleVersion {
        return $this->store->rollbackToVersion(
            ruleSetId: $ruleSetId,
            targetVersionId: $targetVersionId,
            actorType: $actorType,
            actorId: $actorId,
            reason: $reason,
        );
    }

    public function recordDriftDetected(
        int $ruleSetId,
        ?int $ruleVersionId,
        DriftSignal $signal,
        ParsingRuleActorType $actorType = ParsingRuleActorType::System,
        ?int $actorId = null,
    ): ParsingRuleEvent {
        return $this->store->recordEvent(
            ruleSetId: $ruleSetId,
            ruleVersionId: $ruleVersionId,
            eventType: ParsingRuleEventType::DriftDetected,
            actorType: $actorType,
            actorId: $actorId,
            reason: sprintf('[%s] %s', $signal->signalCode, $signal->fieldOrSelector),
            metadata: $signal->toArray(),
        );
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array{validation: RuleValidationResult, rules: array<string, mixed>, hash: ContentHash}
     */
    private function validatedCandidate(int $platformId, StageCode $stage, array $rules, int $schemaVersion,
        ?PlatformDefinition $definition): array
    {
        $validation = $this->validator->validate($stage, $rules, $schemaVersion, $this->resolveDefinition($definition, $platformId));
        if (! $validation->valid) {
            throw new InvalidParsingRuleSet($validation);
        }
        $canonical = $this->validator->hydrateDto($stage, $rules)->toArray();

        return ['validation' => $validation, 'rules' => $canonical, 'hash' => $this->validator->computeCanonicalHash($stage, $canonical)];
    }

    /**
     * @param  array{validation: RuleValidationResult, rules: array<string, mixed>, hash: ContentHash}  $candidate
     */
    private function storeCandidate(int $ruleSetId, array $candidate, ParsingRuleSource $source, string $changeSummary,
        ParsingRuleVersionStatus $status, ?int $createdBy, ParsingRuleActorType $actorType, ?int $actorId): ParsingRuleVersion
    {
        return $this->store->createVersion(
            ruleSetId: $ruleSetId,
            schemaId: $candidate['validation']->schemaId,
            schemaVersion: $candidate['validation']->schemaVersion,
            rulesJson: $candidate['rules'],
            rulesHash: $candidate['hash'],
            source: $source,
            changeSummary: $changeSummary,
            status: $status,
            validationReport: $candidate['validation']->toArray(),
            createdBy: $createdBy,
            actorType: $actorType,
            actorId: $actorId,
        );
    }

    private function resolveDefinition(
        ?PlatformDefinition $definition,
        ?int $platformId = null,
        ?string $platformCode = null,
    ): ?PlatformDefinition {
        if ($definition !== null) {
            return $definition;
        }

        if ($platformCode === null && $platformId !== null) {
            $platformCode = $this->platformReads->platformRow($platformId)?->string('code');
        }

        if ($platformCode === null || trim($platformCode) === '') {
            return null;
        }

        $registry = $this->platformRegistry ?? app(PlatformRegistry::class);

        try {
            return $registry->get(new PlatformCode($platformCode));
        } catch (InvalidPlatformDefinition) {
            return null;
        }
    }
}
