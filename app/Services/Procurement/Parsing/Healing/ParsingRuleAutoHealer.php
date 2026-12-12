<?php

declare(strict_types=1);

namespace App\Services\Procurement\Parsing\Healing;

use App\Dto\Procurement\Parsing\Extraction\DriftSignal;
use App\Dto\Procurement\Parsing\Validation\DryRunVerificationReport;
use App\Dto\Procurement\Platform\Definition\PlatformDefinition;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Enums\Procurement\Parsing\AutoHealMode;
use App\Enums\Procurement\Parsing\ParsingRuleActorType;
use App\Enums\Procurement\Parsing\ParsingRuleEventType;
use App\Enums\Procurement\Parsing\ParsingRuleSource;
use App\Enums\Procurement\Parsing\ParsingRuleVersionStatus;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Exceptions\Procurement\Platform\InvalidPlatformDefinition;
use App\Models\Procurement\Parsing\ParsingRuleSet;
use App\Models\Procurement\Parsing\ParsingRuleVersion;
use App\Repositories\Procurement\Network\SourceCatalogReadRepository;
use App\Repositories\Procurement\Parsing\ParsingRuleReadRepository;
use App\Repositories\Procurement\Parsing\ParsingRuleStoreRepository;
use App\Services\Procurement\Parsing\Validation\ParsingRuleValidator;
use App\Services\Procurement\Platform\PlatformChallengeResolver;
use App\Services\Procurement\Platform\PlatformRegistry;
use Illuminate\Support\Facades\DB;

/**
 * Out-of-band сервис самокоррекции правил парсинга (строго вне fetch/finalizer транзакций).
 */
final class ParsingRuleAutoHealer
{
    public function __construct(
        private readonly ParsingRuleValidator $validator,
        private readonly ParsingRuleDryRunVerifier $verifier,
        private readonly ParsingRuleReadRepository $readRepository,
        private readonly ParsingRuleStoreRepository $storeRepository,
        private readonly CandidateDiscovery $discovery,
        private readonly FallbackPromotion $promotion,
        private readonly ?PlatformChallengeResolver $challenges = null,
        private SourceCatalogReadRepository $platformReads = new SourceCatalogReadRepository,
    ) {}

    /**
     * @param  list<DriftSignal>  $driftSignals
     * @param  array<string, string>|list<array{name: string, part: string, body: string, negative?: bool}>  $samples
     * @param  array<string, string>|list<array{name: string, part: string, body: string, negative?: bool}>  $regressionFixtures
     */
    public function proposeFallbackPromotion(
        ParsingRuleSet $ruleSet,
        array $driftSignals,
        array $samples,
        array $regressionFixtures = [],
        bool $autoActivate = false,
        ParsingRuleActorType $actorType = ParsingRuleActorType::AutoHeal,
        ?int $actorId = null,
    ): ?ParsingRuleVersion {
        if ($ruleSet->auto_heal_mode === AutoHealMode::Disabled) {
            if ($autoActivate) {
                throw new \DomainException('Auto-heal is disabled for this parsing rule set.');
            }

            return null;
        }

        $activeVersion = $this->resolveActiveVersion($ruleSet);

        if ($activeVersion === null) {
            return null;
        }

        $candidateRules = $this->promotion->apply($activeVersion->rules_json, $driftSignals);

        if ($candidateRules === null) {
            return null;
        }

        $this->recordDriftEvents($ruleSet, $activeVersion->id, $driftSignals, $actorType, $actorId);

        return $this->verifyAndPersistCandidate(
            ruleSet: $ruleSet,
            baselineVersion: $activeVersion,
            candidateRules: $candidateRules,
            samples: $samples,
            regressionFixtures: $regressionFixtures,
            changeSummary: 'Auto-heal: продвижение сработавшего fallback-селектора на позицию 0.',
            autoActivate: $autoActivate,
            actorType: $actorType,
            actorId: $actorId,
        );
    }

    /**
     * @param  array<string, string>|list<array{name: string, part: string, body: string, negative?: bool}>  $regressionFixtures
     */
    public function discoverCandidates(
        ParsingRuleSet $ruleSet,
        string $brokenSample,
        ?string $part = null,
        array $regressionFixtures = [],
        bool $autoActivate = false,
        ParsingRuleActorType $actorType = ParsingRuleActorType::AutoHeal,
        ?int $actorId = null,
    ): ?ParsingRuleVersion {
        if ($ruleSet->auto_heal_mode === AutoHealMode::Disabled) {
            if ($autoActivate) {
                throw new \DomainException('Auto-heal is disabled for this parsing rule set.');
            }

            return null;
        }

        $platformCode = $this->platformReads->platformRow($ruleSet->platform_id)?->nullableString('code');
        $platform = $platformCode !== null && $platformCode !== '' ? new PlatformCode($platformCode) : null;
        $challenges = $this->challenges ?? app(PlatformChallengeResolver::class);
        if ($challenges->isChallengeHtml($brokenSample, $platform) || $challenges->isTransientErrorHtml($brokenSample, $platform)) {
            return null;
        }

        $activeVersion = $this->resolveActiveVersion($ruleSet);
        if ($activeVersion === null) {
            return null;
        }

        $candidateRules = $activeVersion->rules_json;
        $discovered = false;
        $effectivePart = $part !== null ? strtolower(trim($part)) : null;

        if ($ruleSet->stage === StageCode::Listing) {
            $discovered = $this->discovery->listing($candidateRules, $brokenSample);
            $samples = [
                [
                    'name' => 'broken_listing_sample',
                    'part' => 'listing',
                    'body' => $brokenSample,
                    'negative' => false,
                ],
            ];
        } elseif ($ruleSet->stage === StageCode::Detail) {
            $discovered = $this->discovery->detail($candidateRules, $brokenSample, $effectivePart);

            $samples = [
                [
                    'name' => 'broken_detail_sample',
                    'part' => $effectivePart ?? 'default',
                    'body' => $brokenSample,
                    'negative' => false,
                ],
            ];
        } else {
            return null;
        }

        if (! $discovered) {
            return null;
        }

        $this->storeRepository->recordEvent(
            ruleSetId: $ruleSet->id,
            ruleVersionId: $activeVersion->id,
            eventType: ParsingRuleEventType::DriftDetected,
            actorType: $actorType,
            actorId: $actorId,
            reason: sprintf('Обнаружен структурный дрейф (%s), запущен поиск кандидата.', $effectivePart ?? $ruleSet->stage->value),
            metadata: ['part' => $effectivePart, 'stage' => $ruleSet->stage->value],
        );

        return $this->verifyAndPersistCandidate(
            ruleSet: $ruleSet,
            baselineVersion: $activeVersion,
            candidateRules: $candidateRules,
            samples: $samples,
            regressionFixtures: $regressionFixtures,
            changeSummary: sprintf('Auto-heal: структурный кандидат по DOM/CSV-якорям (%s).', $effectivePart ?? $ruleSet->stage->value),
            autoActivate: $autoActivate,
            actorType: $actorType,
            actorId: $actorId,
            allowModeAutoActivate: false,
        );
    }

    /**
     * @param  array<string, string>|list<array{name: string, part: string, body: string, negative?: bool}>  $regressionFixtures
     */
    private static function hasNegativeFixture(array $regressionFixtures): bool
    {
        foreach ($regressionFixtures as $fixture) {
            if (is_array($fixture) && ($fixture['negative'] ?? false) === true) {
                return true;
            }
        }

        return false;
    }

    private function resolveActiveVersion(ParsingRuleSet $ruleSet): ?ParsingRuleVersion
    {
        if ($ruleSet->active_version_id === null) {
            return null;
        }

        return $this->readRepository->findVersionPayloadById($ruleSet->active_version_id);
    }

    /**
     * @param  list<DriftSignal>  $driftSignals
     */
    private function recordDriftEvents(
        ParsingRuleSet $ruleSet,
        int $baselineVersionId,
        array $driftSignals,
        ParsingRuleActorType $actorType,
        ?int $actorId,
    ): void {
        foreach ($driftSignals as $signal) {
            $this->storeRepository->recordEvent(
                ruleSetId: $ruleSet->id,
                ruleVersionId: $baselineVersionId,
                eventType: ParsingRuleEventType::DriftDetected,
                actorType: $actorType,
                actorId: $actorId,
                reason: sprintf('[%s] %s', $signal->signalCode, $signal->fieldOrSelector),
                metadata: $signal->toArray(),
            );
        }
    }

    /**
     * @param  array<string, mixed>  $candidateRules
     * @param  array<string, string>|list<array{name: string, part: string, body: string, negative?: bool}>  $samples
     * @param  array<string, string>|list<array{name: string, part: string, body: string, negative?: bool}>  $regressionFixtures
     */
    private function verifyAndPersistCandidate(
        ParsingRuleSet $ruleSet,
        ParsingRuleVersion $baselineVersion,
        array $candidateRules,
        array $samples,
        array $regressionFixtures,
        string $changeSummary,
        bool $autoActivate,
        ParsingRuleActorType $actorType,
        ?int $actorId,
        bool $allowModeAutoActivate = true,
    ): ?ParsingRuleVersion {
        $validation = $this->validator->validate(
            stage: $ruleSet->stage,
            rules: $candidateRules,
            schemaVersion: $baselineVersion->schema_version,
            definition: $this->resolvePlatformDefinition($ruleSet->platform_id),
        );
        if (! $validation->valid) {
            return null;
        }

        $candidateDto = $this->validator->hydrateDto($ruleSet->stage, $candidateRules);
        $canonicalRules = $candidateDto->toArray();
        $rulesHash = $this->validator->computeCanonicalHash($ruleSet->stage, $canonicalRules);

        if ($this->readRepository->findByHash($ruleSet->id, $rulesHash) !== null) {
            return null;
        }

        $baselineDto = $this->validator->hydrateDto($ruleSet->stage, $baselineVersion->rules_json);
        $mergedSamples = $this->mergeSamples($samples, $regressionFixtures);
        $report = $this->verifier->verify($candidateDto, $mergedSamples, $baselineDto);

        if (! $report->passed) {
            return null;
        }

        $validationReport = [
            ...$validation->toArray(),
            'dry_run' => $report->toArray(),
        ];

        $hasSufficientFixtures = $ruleSet->stage === StageCode::Detail
            ? self::hasNegativeFixture($regressionFixtures)
            : $regressionFixtures !== [];
        $explicitActivation = $autoActivate && ($allowModeAutoActivate || $hasSufficientFixtures);

        // The candidate, its two audit events and the optional activation land together:
        // a crash in between must not leave a candidate without its verification record.
        // The rule-set lock serialises concurrent heals: the second one sees the first
        // candidate and stops, and a candidate built on a baseline that is no longer
        // active is kept for review instead of overriding the newer version.
        return DB::transaction(function () use ($ruleSet, $baselineVersion, $validation, $canonicalRules, $rulesHash,
            $changeSummary, $validationReport, $actorType, $actorId, $report, $allowModeAutoActivate, $explicitActivation, $regressionFixtures): ?ParsingRuleVersion {
            $locked = $this->storeRepository->lockRuleSet($ruleSet->id);
            if ($locked->auto_heal_mode === AutoHealMode::Disabled) {
                return null;
            }
            if ($this->readRepository->findByHash($ruleSet->id, $rulesHash) !== null) {
                return null;
            }

            $version = $this->storeRepository->createVersion(
                ruleSetId: $ruleSet->id,
                schemaId: $validation->schemaId,
                schemaVersion: $validation->schemaVersion,
                rulesJson: $canonicalRules,
                rulesHash: $rulesHash,
                source: ParsingRuleSource::AutoHeal,
                changeSummary: $changeSummary,
                status: ParsingRuleVersionStatus::Validated,
                validationReport: $validationReport,
                parentVersionId: $baselineVersion->id,
                createdBy: $actorId,
                actorType: $actorType,
                actorId: $actorId,
            );

            $this->storeRepository->recordEvent(
                ruleSetId: $ruleSet->id,
                ruleVersionId: $version->id,
                eventType: ParsingRuleEventType::CandidateProposed,
                actorType: $actorType,
                actorId: $actorId,
                reason: $changeSummary,
                metadata: ['rules_hash' => $rulesHash->hex],
            );

            $this->storeRepository->recordEvent(
                ruleSetId: $ruleSet->id,
                ruleVersionId: $version->id,
                eventType: ParsingRuleEventType::CandidateVerified,
                actorType: $actorType,
                actorId: $actorId,
                reason: $this->formatVerificationSummary($report),
                metadata: $report->toArray(),
            );

            $automaticActivation = $allowModeAutoActivate
                && $regressionFixtures !== []
                && $locked->auto_heal_mode === AutoHealMode::AutoPromoteFallback;
            if (($explicitActivation || $automaticActivation) && $report->improved && $report->regressions === []
                && $locked->active_version_id === $baselineVersion->id) {
                return $this->storeRepository->activateVersion(
                    ruleSetId: $ruleSet->id,
                    versionId: $version->id,
                    actorType: $actorType,
                    actorId: $actorId,
                    reason: 'Auto-heal: автоматическая активация проверенного кандидата.',
                );
            }

            return $version;
        });
    }

    private function resolvePlatformDefinition(int $platformId): ?PlatformDefinition
    {
        $platformCode = $this->platformReads->platformRow($platformId)?->string('code');
        if ($platformCode === null || trim($platformCode) === '') {
            return null;
        }

        try {
            return app(PlatformRegistry::class)->get(new PlatformCode($platformCode));
        } catch (InvalidPlatformDefinition) {
            return null;
        }
    }

    /**
     * @param  array<string, string>|list<array{name: string, part: string, body: string, negative?: bool}>  $samples
     * @param  array<string, string>|list<array{name: string, part: string, body: string, negative?: bool}>  $regressionFixtures
     * @return list<array{name: string, part: string, body: string, negative: bool}>
     */
    private function mergeSamples(array $samples, array $regressionFixtures): array
    {
        $merged = [];
        foreach ([$samples, $regressionFixtures] as $group) {
            foreach ($group as $key => $item) {
                if (is_string($item)) {
                    $merged[] = [
                        'name' => is_string($key) && $key !== '' ? $key : 'sample_'.(string) $key,
                        'part' => 'default',
                        'body' => $item,
                        'negative' => false,
                    ];
                } else {
                    $merged[] = [
                        'name' => $item['name'],
                        'part' => $item['part'],
                        'body' => $item['body'],
                        'negative' => (bool) ($item['negative'] ?? false),
                    ];
                }
            }
        }

        return $merged;
    }

    private function formatVerificationSummary(DryRunVerificationReport $report): string
    {
        return sprintf(
            'Dry-run: %d/%d пройдено, improved=%s, regressions=%d.',
            $report->passedCount,
            $report->samplesCount,
            $report->improved ? 'yes' : 'no',
            count($report->regressions),
        );
    }
}
