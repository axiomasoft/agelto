<?php

declare(strict_types=1);

use App\Enums\Organization\ProcurementPartyRole;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\AnalysisStatus;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\CoreLlmPurpose;
use App\Enums\Procurement\Ai\CorePromptStep;
use App\Enums\Procurement\Ai\CorrectionReason;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\PromptSuggestionKind;
use App\Enums\Procurement\Ai\PromptSuggestionStatus;
use App\Enums\Procurement\Ai\ReviewStatus;
use App\Enums\Procurement\Ai\ScreeningDecisionReason;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Analyzers\ContractDraft\ContractDraftLlmPurpose;
use App\Enums\Procurement\Analyzers\ContractDraft\ContractDraftPromptStep;
use App\Enums\Procurement\Analyzers\Estimate\EstimatePromptStep;
use App\Enums\Procurement\Analyzers\TechSpec\TechSpecPromptStep;
use App\Enums\Procurement\Crawler\CrawlerMode;
use App\Enums\Procurement\Crawler\ListingSortField;
use App\Enums\Procurement\Crawler\SourceMethod;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Enums\Procurement\Health\PlatformCheckKind;
use App\Enums\Procurement\Health\PlatformCheckVerdict;
use App\Enums\Procurement\Parsing\AutoHealMode;
use App\Enums\Procurement\Parsing\ParsingRuleActorType;
use App\Enums\Procurement\Parsing\ParsingRuleEventType;
use App\Enums\Procurement\Parsing\ParsingRuleSource;
use App\Enums\Procurement\Parsing\ParsingRuleVersionStatus;
use App\Enums\Procurement\Process\Core\AcquisitionKind;
use App\Enums\Procurement\Process\Core\ProcessRunState;
use App\Enums\Procurement\Process\Core\RunKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\ScopeKind;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Procurement\Process\Outcomes\ItemFailureReason;
use App\Enums\Procurement\ProcurementEventType;
use App\Enums\Procurement\ProcurementStatus;
use App\Enums\Procurement\Proxy\ProxyScope;
use App\Filament\Support\AdminPresentation;
use App\Filament\Support\LlmPresentation;
use App\Services\Procurement\ControLlm\Filament\AgeltoPromptScopePresentation;
use ControLlm\Domain\Enums\ComplexityTier;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;
use PHPUnit\Framework\Assert;

test('берёт подписи всех вариантов из Enum', function (string $type): void {
    if (! is_subclass_of($type, BackedEnum::class)) {
        Assert::fail("{$type} должен быть BackedEnum");
    }

    expect(is_subclass_of($type, HasLabel::class))->toBeFalse()
        ->and(is_subclass_of($type, HasColor::class))->toBeFalse();

    $options = AdminPresentation::options($type);
    $format = AdminPresentation::formatter($type);

    expect(array_keys($options))->toBe(array_column($type::cases(), 'value'));

    foreach ($type::cases() as $case) {
        if (! method_exists($case, 'label')) {
            Assert::fail("У {$type} отсутствует label()");
        }

        $label = $case->label();
        $value = (string) $case->value;
        expect(is_string($label) && $label !== '' && $label !== $value)->toBeTrue()
            ->and($options[$value] ?? null)->toBe($label)
            ->and(AdminPresentation::label($type, $case))->toBe($label)
            ->and($format($value))->toBe($label);
    }
})->with([
    ProcurementPartyRole::class,
    AcquisitionKind::class,
    ProcessRunState::class,
    DeferralReason::class,
    BlockedReason::class,
    ItemFailureReason::class,
    PlatformCheckKind::class,
    PlatformCheckVerdict::class,
    RunKind::class,
    ScopeKind::class,
    AutoHealMode::class,
    ParsingRuleVersionStatus::class,
    ParsingRuleSource::class,
    ParsingRuleEventType::class,
    ParsingRuleActorType::class,
    PromptSuggestionKind::class,
    PromptSuggestionStatus::class,
    AnalysisInputMode::class,
    CorrectionReason::class,
    WorkState::class,
    StageCode::class,
    DocumentStatus::class,
    ProcurementEventType::class,
    AnalysisStep::class,
    AnalysisStatus::class,
    ReviewStatus::class,
    AiDocumentType::class,
    ScreeningDisposition::class,
    ScreeningDecisionReason::class,
    EstimateCardinality::class,
    EstimateValidationStatus::class,
    TaxRegime::class,
    ProcurementStatus::class,
    CrawlerMode::class,
    SourceMethod::class,
    ListingSortField::class,
    ProxyScope::class,
]);

test('локализует причины работы и сохраняет незнакомые значения', function (): void {
    expect(AdminPresentation::label(DeferralReason::class, BlockedReason::DeferralLimit->value))->toBe('deferral_limit')
        ->and(AdminPresentation::workReason('deferral_limit'))->toBe('Исчерпан лимит отсрочек')
        ->and(AdminPresentation::workReason('item_retry'))->toBe('Запланирована повторная попытка')
        ->and(AdminPresentation::workReason('contract_rejected'))->toBe('Данные не прошли проверку')
        ->and(AdminPresentation::workReason('legacy_reason'))->toBe('legacy_reason')
        ->and(AdminPresentation::label(AnalysisStatus::class, 'legacy_status'))->toBe('legacy_status')
        ->and(AdminPresentation::label(ComplexityTier::class, 'high'))->toBe('Высокая')
        ->and(AdminPresentation::label(TaxRegime::class, 'usn_vat_5'))->toBe('УСН, НДС 5% (с компенсацией входного НДС)');
});

test('показывает русские подписи типов документов, шагов и назначений LLM', function (): void {
    $presentation = app(AgeltoPromptScopePresentation::class);

    expect(LlmPresentation::documentTypeOptions())->toContain('Смета')
        ->and($presentation->documentTypeLabel(AiDocumentType::Estimate))->toBe('Смета')
        ->and(LlmPresentation::promptStepOptions(steps: [CorePromptStep::Global]))
        ->toBe(['global' => 'Общие правила'])
        ->and(LlmPresentation::purposeOptions(purposes: [CoreLlmPurpose::Screening]))
        ->toBe(['screening' => 'Скрининг документа'])
        ->and($presentation->promptStepLabel(TechSpecPromptStep::ExtractionSummary))->toBe('Резюме технического задания')
        ->and($presentation->stepOptionsFor(AiDocumentType::TechSpec))->toHaveKey('extraction:tech_spec_summary', 'Резюме технического задания');

    $estimateOptions = $presentation->stepOptionsFor(AiDocumentType::Estimate);
    foreach ([EstimatePromptStep::ExtractionColumnMapper, EstimatePromptStep::ExtractionAttachedFull, EstimatePromptStep::ExtractionRepair] as $step) {
        expect($estimateOptions[$step->value] ?? null)->toBe($step->label())
            ->and($step->label() === $step->value)->toBeFalse();
    }

    expect($presentation->documentTypeLabel(AiDocumentType::ContractDraft))->toBe('Проект договора')
        ->and($presentation->promptStepLabel(ContractDraftPromptStep::ExtractionContractDraft))->toBe('Извлечение проекта договора и графика')
        ->and($presentation->stepOptionsFor(AiDocumentType::ContractDraft))
        ->toHaveKey('extraction:contract_draft', 'Извлечение проекта договора и графика')
        ->and(LlmPresentation::purposeOptions(purposes: [ContractDraftLlmPurpose::ExtractContractDraft]))
        ->toBe(['extract_contract_draft' => 'Извлечение условий проекта договора'])
        ->and(TaskPurpose::ExtractContractDraft->label())->toBe('Извлечение условий проекта договора');
});
