<?php

declare(strict_types=1);

use App\Dto\Procurement\Intelligence\Package\SubjectRef;
use App\Models\Procurement\Ai\Analysis;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ProposalReviewItem;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ProposalValidationContext;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ValidatedTechSpecProposal;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentManifest;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentNavigationType;
use App\Services\Procurement\Analyzers\TechSpec\Review\TechSpecReview;
use App\Services\Procurement\Analyzers\TechSpec\Review\TechSpecReviewBuilder;
use App\Services\Procurement\Analyzers\TechSpec\TechSpecAnalyzer;
use App\Services\Procurement\Analyzers\TechSpec\Validation\TechSpecProposalValidator;

/**
 * Канонический положительный пример `checks/tech-spec-proposal.json` (встроен, т.к. rig не монтирует `backlog/`).
 *
 * @return array<string, mixed>
 */
function reviewTestCanonicalProposal(?string $actor = null, ?string $quote = null): array
{
    $actorValue = $actor ?? 'contractor';
    $quoteValue = $quote ?? ($actorValue === 'customer'
        ? 'Заказчик поставляет для НС-1 4 насоса.'
        : 'Подрядчик поставляет для НС-1 4 насоса.');

    return [
        'schema' => 'tech-spec-proposal/2',
        'claims' => [
            [
                'id' => 'a1',
                'value_kind' => 'quantity',
                'item' => 'n1',
                'name' => 'насос',
                'role' => 'required',
                'actor' => $actorValue,
                'provenance_tier' => 'text',
                'null_reason' => null,
                'quantity' => '4',
                'unit_raw' => 'шт',
                'evidence' => [
                    [
                        'fragment_id' => 'p4-7',
                        'quote' => $quoteValue,
                    ],
                ],
            ],
            [
                'id' => 'a2',
                'value_kind' => 'numeric_range',
                'item' => 'n1',
                'parameter' => 'flow_per_unit',
                'operator' => 'gte',
                'value' => '40',
                'unit_raw' => 'м³/ч',
                'provenance_tier' => 'text',
                'null_reason' => null,
                'evidence' => [
                    [
                        'fragment_id' => 'p4-7',
                        'quote' => 'Подача каждого не менее 40 м³/ч.',
                    ],
                ],
            ],
        ],
        'tags' => [
            [
                'axis' => 'equipment',
                'label' => 'насос',
                'claim_ids' => ['a1'],
            ],
        ],
        'review' => [
            [
                'text' => $actorValue === 'customer'
                    ? 'Заказчик поставляет четыре насоса для НС-1.'
                    : 'Подрядчик поставляет четыре насоса для НС-1.',
                'claim_ids' => ['a1'],
            ],
            [
                'text' => 'Минимальная подача каждого насоса составляет 40 м³/ч.',
                'claim_ids' => ['a2'],
            ],
        ],
        'issues' => [],
    ];
}

/**
 * @param  list<int>  $presentPages
 * @param  list<int>  $missingPages
 */
function buildReviewTestManifest(
    string $text,
    int $procurementId = 1001,
    int $documentVersionId = 5001,
    int $representationId = 9001,
    int $sourceUnits = 4,
    array $presentPages = [1, 2, 3, 4],
    bool $complete = true,
    array $missingPages = [],
): FragmentManifest {
    $pages = array_map(
        static fn (int $page): array => ['page' => $page, 'status' => 'native_text'],
        $presentPages,
    );

    $coverage = [
        'complete' => $complete,
        'unit' => 'page',
        'source_units' => $sourceUnits,
        'covered' => $complete ? [[0, $sourceUnits]] : [[0, count($presentPages)]],
        'missing' => $missingPages,
        'pages' => $pages,
    ];

    return FragmentManifest::build(
        subject: SubjectRef::procurement($procurementId),
        documentVersionId: $documentVersionId,
        representationId: $representationId,
        text: $text,
        expectedContentHash: hash('sha256', $text),
        coverageManifest: $coverage,
    );
}

function reviewTestFourPageText(string $p47 = 'Подрядчик поставляет для НС-1 4 насоса. Подача каждого не менее 40 м³/ч.'): string
{
    return implode("\n", [
        '[page:1]',
        'Раздел 1. Общие сведения об объекте строительства.',
        '',
        '[page:2]',
        'Раздел 2. Требования к монтажным работам.',
        '',
        '[page:3]',
        'Раздел 3. Требования к приёмке и испытаниям.',
        '',
        '[page:4]',
        'Пункт 1. Общие положения раздела насосного оборудования.',
        '',
        'Пункт 2. Климатическое исполнение УХЛ4.',
        '',
        'Пункт 3. Напряжение питания электродвигателей 380 В.',
        '',
        'Пункт 4. Степень защиты корпуса оборудования.',
        '',
        'Пункт 5. Комплектность поставки технической документации.',
        '',
        'Пункт 6. Требования к испытаниям на заводе-изготовителе.',
        '',
        $p47,
    ]);
}

function reviewTestThreePageWithoutPage4Text(): string
{
    return implode("\n", [
        '[page:1]',
        'Раздел 1. Общие сведения об объекте строительства.',
        '',
        '[page:2]',
        'Раздел 2. Требования к монтажным работам.',
        '',
        '[page:3]',
        'Раздел 3. Требования к приёмке и испытаниям.',
    ]);
}

function validateProposalForReview(
    array $proposal,
    FragmentManifest $manifest,
): ValidatedTechSpecProposal {
    $json = (string) json_encode($proposal, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

    return (new TechSpecProposalValidator)->validate(
        rawProposal: $json,
        manifest: $manifest,
        context: new ProposalValidationContext,
    );
}

test('AC-1: положительный пример checks/tech-spec-proposal.json собирает ожидаемый обзор со ссылкой на п. 7 и отбрасывает неподдержанные фразы', function (): void {
    $manifest = buildReviewTestManifest(reviewTestFourPageText());
    $validated = validateProposalForReview(reviewTestCanonicalProposal(), $manifest);

    expect($validated->isValid())->toBeTrue();

    $withUnsupported = new ValidatedTechSpecProposal(
        valid: $validated->valid,
        schemaValid: $validated->schemaValid,
        semanticValid: $validated->semanticValid,
        proposal: $validated->proposal,
        subject: $validated->subject,
        documentVersionId: $validated->documentVersionId,
        representationId: $validated->representationId,
        contentHash: $validated->contentHash,
        coverage: $validated->coverage,
        piiState: $validated->piiState,
        redactorVersion: $validated->redactorVersion,
        redactedCounts: $validated->redactedCounts,
        claims: $validated->claims,
        rejectedClaimIds: $validated->rejectedClaimIds,
        tags: $validated->tags,
        review: [
            ...$validated->review,
            new ProposalReviewItem(text: 'Выдуманная фраза без опоры.', claimIds: ['missing-claim']),
            new ProposalReviewItem(text: 'Фраза вообще без ссылок.', claimIds: []),
        ],
        issues: $validated->issues,
        errors: $validated->errors,
    );

    $review = (new TechSpecReviewBuilder)->build($withUnsupported, $manifest);

    expect($review->summaryText)->toBe('4 насоса, каждый от 40 м³/ч, поставляет подрядчик')
        ->and($review->hasContractorSupply())->toBeTrue()
        ->and($review->contractorSupplyClaims)->toHaveCount(1)
        ->and($review->withdrawnClaims)->toBe([])
        ->and($review->targets)->toHaveCount(1)
        ->and($review->targets[0]->navigationType)->toBe(FragmentNavigationType::VerifiedOriginalPage)
        ->and($review->targets[0]->originalPage)->toBe(4)
        ->and($review->targets[0]->fragmentId)->toBe('p4-7')
        ->and($review->targets[0]->heading)->toBe('п. 7')
        ->and($review->targets[0]->label())->toBe('стр. 4, п. 7')
        ->and($review->droppedPhrases)->toHaveCount(2);

    $droppedReasons = array_column($review->droppedPhrases, 'reason');
    expect($droppedReasons)->toContain(TechSpecReviewBuilder::REASON_UNSUPPORTED_CLAIM)
        ->and($droppedReasons)->toContain(TechSpecReviewBuilder::REASON_EMPTY_CLAIM_REFS);

    $sentenceTexts = array_map(static fn ($sentence): string => $sentence->text, $review->sentences);
    expect($sentenceTexts)->toContain('4 насоса, каждый от 40 м³/ч, поставляет подрядчик')
        ->and($sentenceTexts)->not->toContain('Выдуманная фраза без опоры.')
        ->and($sentenceTexts)->not->toContain('Фраза вообще без ссылок.');
});

test('AC-1: явный заголовок фрагмента сохраняется в навигационной ссылке', function (): void {
    $manifest = buildReviewTestManifest(reviewTestFourPageText());
    $validated = validateProposalForReview(reviewTestCanonicalProposal(), $manifest);

    $review = (new TechSpecReviewBuilder)->build(
        validated: $validated,
        manifest: $manifest,
        headingsByFragment: ['p4-7' => 'п. 7. Насосное оборудование НС-1'],
    );

    expect($review->targets[0]->heading)->toBe('п. 7. Насосное оборудование НС-1')
        ->and($review->targets[0]->label())->toBe('стр. 4, п. 7. Насосное оборудование НС-1');
});

test('AC-2: смена стороны contractor -> customer пересобирает обзор и классификацию отбора', function (): void {
    $builder = new TechSpecReviewBuilder;

    $contractorManifest = buildReviewTestManifest(reviewTestFourPageText());
    $contractorValidated = validateProposalForReview(reviewTestCanonicalProposal(actor: 'contractor'), $contractorManifest);
    $contractorReview = $builder->build($contractorValidated, $contractorManifest);

    $customerManifest = buildReviewTestManifest(
        reviewTestFourPageText('Заказчик поставляет для НС-1 4 насоса. Подача каждого не менее 40 м³/ч.'),
    );
    $customerValidated = validateProposalForReview(reviewTestCanonicalProposal(actor: 'customer'), $customerManifest);
    $customerReview = $builder->build($customerValidated, $customerManifest);

    expect($contractorReview->summaryText)->toBe('4 насоса, каждый от 40 м³/ч, поставляет подрядчик')
        ->and($contractorReview->hasContractorSupply())->toBeTrue()
        ->and($contractorReview->contractorSupplyClaims)->toHaveCount(1);

    expect($customerReview->summaryText)->toBe('4 насоса, каждый от 40 м³/ч, поставляет заказчик')
        ->and($customerReview->hasContractorSupply())->toBeFalse()
        ->and($customerReview->contractorSupplyClaims)->toBe([]);
});

test('AC-2: удаление страницы отзывает утверждение с явной причиной и убирает его из обзора', function (): void {
    $fullManifest = buildReviewTestManifest(reviewTestFourPageText());
    $validated = validateProposalForReview(reviewTestCanonicalProposal(), $fullManifest);

    $manifestWithoutPage4 = buildReviewTestManifest(
        text: reviewTestThreePageWithoutPage4Text(),
        sourceUnits: 4,
        presentPages: [1, 2, 3],
        complete: false,
        missingPages: [4],
    );

    $review = (new TechSpecReviewBuilder)->build($validated, $manifestWithoutPage4);

    expect($review->activeClaims)->toBe([])
        ->and($review->contractorSupplyClaims)->toBe([])
        ->and($review->hasContractorSupply())->toBeFalse()
        ->and($review->sentences)->toBe([])
        ->and($review->targets)->toBe([])
        ->and($review->hasGaps)->toBeTrue()
        ->and($review->withdrawnClaims)->toHaveCount(2)
        ->and($review->summaryText)->toContain('page_deleted');

    $withdrawnReasons = array_unique(array_column($review->withdrawnClaims, 'reason'));
    expect($withdrawnReasons)->toBe([TechSpecReviewBuilder::REASON_PAGE_DELETED]);

    $droppedReasons = array_unique(array_column($review->droppedPhrases, 'reason'));
    expect($droppedReasons)->toBe([TechSpecReviewBuilder::REASON_CLAIM_WITHDRAWN]);
});

test('AC-2: два владельца с одинаковым текстом строго изолируют ссылки и не смешивают манифесты', function (): void {
    $identicalText = reviewTestFourPageText();

    $manifestA = buildReviewTestManifest(
        text: $identicalText,
        procurementId: 1001,
        documentVersionId: 5001,
        representationId: 9001,
    );
    $manifestB = buildReviewTestManifest(
        text: $identicalText,
        procurementId: 2002,
        documentVersionId: 6002,
        representationId: 9002,
    );

    $validatedA = validateProposalForReview(reviewTestCanonicalProposal(), $manifestA);
    $validatedB = validateProposalForReview(reviewTestCanonicalProposal(), $manifestB);

    $builder = new TechSpecReviewBuilder;
    $reviewA = $builder->build($validatedA, $manifestA);
    $reviewB = $builder->build($validatedB, $manifestB);

    expect($reviewA->targets[0]->matchesOwner(SubjectRef::procurement(1001), 5001))->toBeTrue()
        ->and($reviewA->targets[0]->matchesOwner(SubjectRef::procurement(2002), 6002))->toBeFalse()
        ->and($reviewB->targets[0]->matchesOwner(SubjectRef::procurement(2002), 6002))->toBeTrue()
        ->and($reviewB->targets[0]->matchesOwner(SubjectRef::procurement(1001), 5001))->toBeFalse();

    // Попытка собрать обзор владельца A на манифесте владельца B с тем же текстом обязана отозвать ссылки.
    $crossReview = $builder->build($validatedA, $manifestB);

    expect($crossReview->activeClaims)->toBe([])
        ->and($crossReview->targets)->toBe([])
        ->and($crossReview->hasGaps)->toBeTrue()
        ->and(array_unique(array_column($crossReview->withdrawnClaims, 'reason')))
        ->toBe([TechSpecReviewBuilder::REASON_OWNER_MISMATCH]);
});

test('негатив: без подтверждённых координат оригинала выдаётся только representation_block без выдуманного номера страницы', function (): void {
    $unverifiedText = implode("\n\n", [
        'Пункт 1. Подрядчик поставляет для НС-1 4 насоса. Подача каждого не менее 40 м³/ч.',
    ]);

    $manifest = FragmentManifest::build(
        subject: SubjectRef::procurement(3003),
        documentVersionId: 7003,
        representationId: 9003,
        text: $unverifiedText,
        expectedContentHash: hash('sha256', $unverifiedText),
        coverageManifest: ['unit' => 'block', 'complete' => true, 'source_units' => 1],
    );

    $proposal = reviewTestCanonicalProposal();
    $proposal['claims'][0]['evidence'][0]['fragment_id'] = 'b1-1';
    $proposal['claims'][1]['evidence'][0]['fragment_id'] = 'b1-1';

    $validated = validateProposalForReview($proposal, $manifest);
    $review = (new TechSpecReviewBuilder)->build($validated, $manifest);

    expect($review->targets)->toHaveCount(1)
        ->and($review->targets[0]->navigationType)->toBe(FragmentNavigationType::RepresentationBlock)
        ->and($review->targets[0]->originalPage)->toBeNull()
        ->and($review->targets[0]->toArray())->not->toHaveKey('page')
        ->and($review->targets[0]->label())->toBe('блок 1, п. 1');
});

test('негатив и детерминизм: TechSpecAnalyzer корректно обрабатывает v2 и битый payload без исключений и соблюдает порядок', function (): void {
    $manifest = buildReviewTestManifest(reviewTestFourPageText());
    $validated = validateProposalForReview(reviewTestCanonicalProposal(), $manifest);
    $builder = new TechSpecReviewBuilder;

    $reviewFirst = $builder->build($validated, $manifest);
    $reviewSecond = $builder->build($validated, $manifest);

    expect($reviewFirst->toArray())->toBe($reviewSecond->toArray());

    $analyzer = new TechSpecAnalyzer;

    $v2Analysis = new Analysis;
    $v2Analysis->result = collect($reviewFirst->toArray());
    $v2Summary = $analyzer->summarize($v2Analysis);

    expect($v2Summary->title)->toBe('4 насоса, каждый от 40 м³/ч, поставляет подрядчик')
        ->and(count($v2Summary->metrics))->toBeLessThanOrEqual(TechSpecReview::MAX_SUMMARY_METRICS)
        ->and($v2Summary->metrics[0]->value)->toBe(2)
        ->and($v2Summary->metrics[1]->value)->toBe(1);

    // Частично битый v2 payload не должен бросать исключение или пропускать HTML.
    $brokenAnalysis = new Analysis;
    $brokenAnalysis->result = collect([
        'schema' => TechSpecReview::SCHEMA_VERSION,
        'summary_text' => ['not-a-string'],
        'counts' => 'corrupted',
        'active_claims' => 'invalid',
        'withdrawn_claims' => [['claim_id' => 'a1', 'reason' => 'page_deleted']],
    ]);
    $brokenSummary = $analyzer->summarize($brokenAnalysis);

    expect($brokenSummary->title)->toBe('ТЗ: обзор недоступен (неполный формат v2)')
        ->and(count($brokenSummary->metrics))->toBeLessThanOrEqual(TechSpecReview::MAX_SUMMARY_METRICS)
        ->and($brokenSummary->metrics[0]->value)->toBe(0)
        ->and($brokenSummary->metrics[3]->value)->toBe(1);

    // HTML-теги из summary_text вырезаются.
    $htmlAnalysis = new Analysis;
    $htmlAnalysis->result = collect([
        'schema' => TechSpecReview::SCHEMA_VERSION,
        'summary_text' => '<b>4 насоса</b> <script>alert(1)</script>',
        'counts' => ['active_claims' => 1],
    ]);
    expect($analyzer->summarize($htmlAnalysis)->title)->toBe('4 насоса alert(1)');
});
