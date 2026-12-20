<?php

declare(strict_types=1);

use App\Dto\Procurement\Intelligence\Package\SubjectRef;
use App\Repositories\Procurement\Ai\Execution\AnalysisInputRepository;
use App\Services\Procurement\Analyzers\TechSpec\Input\AnalysisInputFragmentMetadataReader;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentLocator;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentLocatorResult;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentManifest;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentMetadataReader;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentNavigationType;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentPart;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentPartKind;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentRepresentationMetadata;
use App\Services\Procurement\Analyzers\TechSpec\Input\ManifestHashDriftException;
use App\Services\Procurement\Screening\ScreeningPreviewBuilder;

/**
 * @param  list<array{page: int, status: string}>  $pages
 * @param  list<array{0: int, 1: int}>  $covered
 * @param  list<int|array{0: int, 1: int}>  $missing
 */
function pageCoverageJson(
    int $sourceUnits,
    array $pages,
    bool $complete = true,
    array $covered = [],
    array $missing = [],
): string {
    return (string) json_encode([
        'complete' => $complete,
        'unit' => 'page',
        'source_units' => $sourceUnits,
        'covered' => $covered !== [] ? $covered : [[0, $sourceUnits]],
        'missing' => $missing,
        'pages' => $pages,
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

test('3-страничное ТЗ: индексирует заголовок, строку и сноску, а повтор заголовка таблицы на стр. 2 помечает как контекст без удвоения', function (): void {
    $subject = SubjectRef::procurement(101);
    $text = implode("\n", [
        '[page:1]',
        '| № | Наименование оборудования | Ед. изм. | Кол-во |',
        '|---|---|---|---|',
        '',
        '[page:2]',
        '| № | Наименование оборудования | Ед. изм. | Кол-во |',
        '| 1 | Насос центробежный НС-1 | шт | 4 |',
        '',
        '[page:3]',
        '* Оборудование по п. 1 передаёт заказчик.',
    ]);

    $hash = hash('sha256', $text);
    $coverageJson = pageCoverageJson(3, [
        ['page' => 1, 'status' => 'native_text'],
        ['page' => 2, 'status' => 'native_text'],
        ['page' => 3, 'status' => 'ocr_text'],
    ]);

    $reader = new class($hash, $coverageJson) implements FragmentMetadataReader
    {
        public function __construct(
            private readonly string $hash,
            private readonly string $coverageJson,
        ) {}

        public function read(int $documentVersionId, int $representationId): ?FragmentRepresentationMetadata
        {
            if ($documentVersionId !== 1001 || $representationId !== 501) {
                return null;
            }

            return new FragmentRepresentationMetadata(
                documentVersionId: $documentVersionId,
                representationId: $representationId,
                kind: 'text',
                contentHash: $this->hash,
                pageCount: 3,
                coverageSchemaVersion: 1,
                coverageManifestJson: $this->coverageJson,
            );
        }
    };

    $metadata = $reader->read(1001, 501);
    expect($metadata)->not->toBeNull();

    $manifest = FragmentManifest::fromMetadata($subject, $metadata, $text);

    expect($manifest->coverage->isComplete())->toBeTrue()
        ->and($manifest->coverage->hasGaps())->toBeFalse()
        ->and($manifest->coverage->expected)->toBe(3)
        ->and($manifest->coverage->checked)->toBe(3)
        ->and($manifest->coverage->missing)->toBe([])
        ->and($manifest->navigationType)->toBe(FragmentNavigationType::VerifiedOriginalPage)
        ->and($manifest->parts)->toHaveCount(4);

    $header = $manifest->part('p1-1');
    $repeatedHeader = $manifest->part('p2-1');
    $row = $manifest->part('p2-2');
    $footnote = $manifest->part('p3-1');

    expect($header)->not->toBeNull()
        ->and($header->kind)->toBe(FragmentPartKind::TableHeader)
        ->and($header->isContextOnly)->toBeFalse()
        ->and($header->originalPage)->toBe(1);

    expect($repeatedHeader)->not->toBeNull()
        ->and($repeatedHeader->kind)->toBe(FragmentPartKind::ContextHeader)
        ->and($repeatedHeader->isContextOnly)->toBeTrue()
        ->and($repeatedHeader->repeatsFragmentId)->toBe('p1-1')
        ->and($repeatedHeader->originalPage)->toBe(2);

    expect($row)->not->toBeNull()
        ->and($row->kind)->toBe(FragmentPartKind::TableRow)
        ->and($row->isContextOnly)->toBeFalse()
        ->and($row->originalPage)->toBe(2);

    expect($footnote)->not->toBeNull()
        ->and($footnote->kind)->toBe(FragmentPartKind::Footnote)
        ->and($footnote->isContextOnly)->toBeFalse()
        ->and($footnote->originalPage)->toBe(3);

    // Повтор заголовка не попадает в активные строки и не удваивает количество.
    expect($manifest->tableRows())->toHaveCount(1)
        ->and($manifest->tableRows()[0]->id)->toBe('p2-2')
        ->and($manifest->contextParts())->toHaveCount(1)
        ->and($manifest->contextParts()[0]->id)->toBe('p2-1')
        ->and($manifest->nonContextParts())->toHaveCount(3);

    // Все диапазоны charStart..charEnd точно соответствуют исходному тексту.
    foreach ($manifest->parts as $part) {
        $slice = mb_substr($text, $part->charStart, $part->charEnd - $part->charStart, 'UTF-8');
        expect($slice)->toBe($part->text);
    }

    $locator = new FragmentLocator($manifest);
    $resolvedRow = $locator->locate(
        fragmentId: 'p2-2',
        representationId: 501,
        contentHash: $hash,
        documentVersionId: 1001,
        subject: $subject,
        quote: 'Насос центробежный НС-1',
    );

    expect($resolvedRow->resolved)->toBeTrue()
        ->and($resolvedRow->errorCode)->toBeNull()
        ->and($resolvedRow->navigationType)->toBe(FragmentNavigationType::VerifiedOriginalPage)
        ->and($resolvedRow->originalPage)->toBe(2)
        ->and($resolvedRow->locator())->toMatchArray([
            'fragment_id' => 'p2-2',
            'document_version_id' => 1001,
            'representation_id' => 501,
            'navigation_type' => 'original_page',
            'page' => 2,
        ]);
});

test('пропуск страницы 2 ([page:1] и [page:3]) фиксирует явный пробел в Coverage и не склеивает страницы молча', function (): void {
    $subject = SubjectRef::procurement(102);
    $text = implode("\n", [
        '[page:1]',
        '| № | Наименование | Кол-во |',
        '',
        '[page:3]',
        '* Примечание: монтаж выполняет заказчик.',
    ]);

    $hash = hash('sha256', $text);
    $coverageJson = pageCoverageJson(
        sourceUnits: 3,
        pages: [
            ['page' => 1, 'status' => 'native_text'],
            ['page' => 3, 'status' => 'native_text'],
        ],
        complete: false,
        covered: [[0, 1], [2, 3]],
        missing: [[1, 2]],
    );

    $manifest = FragmentManifest::build(
        subject: $subject,
        documentVersionId: 1002,
        representationId: 502,
        text: $text,
        expectedContentHash: $hash,
        coverageManifest: $coverageJson,
    );

    expect($manifest->coverage->hasGaps())->toBeTrue()
        ->and($manifest->coverage->isComplete())->toBeFalse()
        ->and($manifest->coverage->expected)->toBe(3)
        ->and($manifest->coverage->checked)->toBe(2)
        ->and($manifest->coverage->missing)->toBe([2])
        ->and($manifest->coverage->reason)->toBe('missing_pages');

    $pagesFound = array_values(array_unique(array_map(
        static fn (FragmentPart $part): ?int => $part->originalPage,
        $manifest->parts,
    )));

    expect($pagesFound)->toBe([1, 3])
        ->and($manifest->part('p1-1')?->originalPage)->toBe(1)
        ->and($manifest->part('p3-1')?->originalPage)->toBe(3)
        ->and($manifest->part('p2-1'))->toBeNull();
});

test('чужой fragment_id, второе представление той же версии, чужой субъект и несовпадение цитаты жёстко отклоняются', function (): void {
    $ownerA = SubjectRef::procurement(201);
    $ownerB = SubjectRef::procurement(202);

    $text = "[page:1]\nПодрядчик поставляет для НС-1 4 насоса.";
    $hash = hash('sha256', $text);
    $coverageJson = pageCoverageJson(1, [['page' => 1, 'status' => 'native_text']]);

    $manifest = FragmentManifest::build(
        subject: $ownerA,
        documentVersionId: 2001,
        representationId: 601,
        text: $text,
        expectedContentHash: $hash,
        coverageManifest: $coverageJson,
    );

    $locator = new FragmentLocator($manifest);

    // 1. Чужой fragment_id
    $unknown = $locator->locate('p4-7', representationId: 601, contentHash: $hash);
    expect($unknown->resolved)->toBeFalse()
        ->and($unknown->errorCode)->toBe(FragmentLocatorResult::ERROR_UNKNOWN_FRAGMENT)
        ->and($unknown->part)->toBeNull();

    // 2. Второе представление той же версии (representationId 602 вместо 601)
    $secondRepresentation = $locator->locate('p1-1', representationId: 602, contentHash: $hash, documentVersionId: 2001);
    expect($secondRepresentation->resolved)->toBeFalse()
        ->and($secondRepresentation->errorCode)->toBe(FragmentLocatorResult::ERROR_REPRESENTATION_MISMATCH)
        ->and($secondRepresentation->part)->toBeNull();

    // 3. Другая версия документа
    $otherVersion = $locator->locate('p1-1', representationId: 601, contentHash: $hash, documentVersionId: 2002);
    expect($otherVersion->resolved)->toBeFalse()
        ->and($otherVersion->errorCode)->toBe(FragmentLocatorResult::ERROR_VERSION_MISMATCH);

    // 4. Одинаковый текст у двух владельцев: ссылки не переходят между владельцами
    $otherOwner = $locator->locate('p1-1', representationId: 601, contentHash: $hash, subject: $ownerB);
    expect($otherOwner->resolved)->toBeFalse()
        ->and($otherOwner->errorCode)->toBe(FragmentLocatorResult::ERROR_SUBJECT_MISMATCH);

    // 5. Несовпадающая цитата
    $badQuote = $locator->locate('p1-1', representationId: 601, contentHash: $hash, quote: '40 насосов');
    expect($badQuote->resolved)->toBeFalse()
        ->and($badQuote->errorCode)->toBe(FragmentLocatorResult::ERROR_QUOTE_MISMATCH);
});

test('разметка без достоверной нумерации страниц (unit=section/row или без pages[]) выдаёт только representation_block и никогда не выдумывает номер страницы', function (string $unit, string $coverageJson, string $text): void {
    $subject = SubjectRef::procurement(301);
    $hash = hash('sha256', $text);

    $manifest = FragmentManifest::build(
        subject: $subject,
        documentVersionId: 3001,
        representationId: 701,
        text: $text,
        expectedContentHash: $hash,
        coverageManifest: $coverageJson,
        representationKind: $unit === 'row' ? 'text_grid' : 'text',
    );

    expect($manifest->navigationType)->toBe(FragmentNavigationType::RepresentationBlock)
        ->and($manifest->parts)->not->toBeEmpty();

    $locator = new FragmentLocator($manifest);

    foreach ($manifest->parts as $part) {
        expect($part->navigationType)->toBe(FragmentNavigationType::RepresentationBlock)
            ->and($part->originalPage)->toBeNull()
            ->and($part->id)->toStartWith('b')
            ->and($part->locator())->not->toHaveKey('page')
            ->and($part->locator()['navigation_type'])->toBe('representation_block');

        $located = $locator->locate($part->id, representationId: 701, contentHash: $hash);
        expect($located->resolved)->toBeTrue()
            ->and($located->navigationType)->toBe(FragmentNavigationType::RepresentationBlock)
            ->and($located->originalPage)->toBeNull()
            ->and($located->locator())->not->toHaveKey('page');
    }
})->with([
    'section unit (DOCX/HTML)' => [
        'section',
        (string) json_encode([
            'complete' => true,
            'unit' => 'section',
            'source_units' => 2,
            'covered' => [[0, 2]],
            'missing' => [],
        ], JSON_THROW_ON_ERROR),
        "=== Раздел 1 ===\nОбщие требования к поставке.\n=== Раздел 2 ===\nПодрядчик поставляет 4 насоса.",
    ],
    'row unit (XLSX text_grid)' => [
        'row',
        (string) json_encode([
            'complete' => true,
            'unit' => 'row',
            'source_units' => 2,
            'covered' => [[0, 2]],
            'missing' => [],
        ], JSON_THROW_ON_ERROR),
        "№\tНаименование\tКол-во\n1\tНасос НС-1\t4",
    ],
    'page unit without verified pages proof' => [
        'page',
        (string) json_encode([
            'complete' => true,
            'unit' => 'page',
            'source_units' => 1,
            'covered' => [[0, 1]],
            'missing' => [],
        ], JSON_THROW_ON_ERROR),
        "[page:1]\nТекст без подтверждения соответствия странице оригинала.",
    ],
]);

test('изменение content_hash того же representation_id немедленно останавливает операцию (ManifestHashDriftException)', function (): void {
    $subject = SubjectRef::procurement(401);
    $originalText = "[page:1]\nПодрядчик поставляет 4 насоса.";
    $mutatedText = "[page:1]\nПодрядчик поставляет 40 насосов.";
    $originalHash = hash('sha256', $originalText);
    $mutatedHash = hash('sha256', $mutatedText);
    $coverageJson = pageCoverageJson(1, [['page' => 1, 'status' => 'native_text']]);

    // 1. Drift на этапе сборки манифеста
    expect(fn () => FragmentManifest::build(
        subject: $subject,
        documentVersionId: 4001,
        representationId: 801,
        text: $mutatedText,
        expectedContentHash: $originalHash,
        coverageManifest: $coverageJson,
    ))->toThrow(ManifestHashDriftException::class);

    // 2. Drift после сборки манифеста при обращении к FragmentLocator
    $manifest = FragmentManifest::build(
        subject: $subject,
        documentVersionId: 4001,
        representationId: 801,
        text: $originalText,
        expectedContentHash: $originalHash,
        coverageManifest: $coverageJson,
    );

    $locator = new FragmentLocator($manifest);

    try {
        $locator->locate('p1-1', representationId: 801, contentHash: $mutatedHash);
        $this->fail('Expected ManifestHashDriftException to be thrown on hash drift.');
    } catch (ManifestHashDriftException $e) {
        expect($e->representationId)->toBe(801)
            ->and($e->expectedHash)->toBe($originalHash)
            ->and($e->actualHash)->toBe($mutatedHash)
            ->and(ManifestHashDriftException::ERROR_CODE)->toBe('input_changed');
    }

    expect(fn () => $locator->verifyText($mutatedText))
        ->toThrow(ManifestHashDriftException::class);
});

test('детерминированные fragment_id, диапазоны и отпечаток при повторных построениях на одинаковом входе', function (): void {
    $subject = SubjectRef::procurement(501);
    $text = implode("\n", [
        '[page:1]',
        '| № | Наименование | Кол-во |',
        '| 1 | Насос НС-1 | 4 |',
        '',
        '[page:2]',
        '| № | Наименование | Кол-во |',
        '| 2 | Клапан обратный | 8 |',
        '* Монтаж входит в стоимость.',
    ]);

    $hash = hash('sha256', $text);
    $coverageJson = pageCoverageJson(2, [
        ['page' => 1, 'status' => 'native_text'],
        ['page' => 2, 'status' => 'native_text'],
    ]);

    $first = FragmentManifest::build($subject, 5001, 901, $text, $hash, $coverageJson);
    $second = FragmentManifest::build($subject, 5001, 901, $text, $hash, $coverageJson);

    expect($first->fingerprint())->toBe($second->fingerprint())
        ->and(array_map(static fn (FragmentPart $p): array => $p->locator(), $first->parts))
        ->toBe(array_map(static fn (FragmentPart $p): array => $p->locator(), $second->parts));
});

test('длинное приложение (> 6 страниц и > 32 768 символов вне окна ScreeningPreviewBuilder) полностью индексируется и находит пункт в середине', function (): void {
    $subject = SubjectRef::procurement(601);
    $totalPages = 12;
    $targetPage = 7; // Вне первых 4 и последних 2 страниц окна ScreeningPreviewBuilder.
    $targetSentence = 'Пункт 7.14. Подрядчик поставляет для НС-1 4 насоса. Подача каждого не менее 40 м³/ч.';

    $fillerParagraph = str_repeat('Технические требования к вспомогательному оборудованию и узлам обвязки объекта строительства. ', 40);
    $pageBlocks = [];
    $pageProofs = [];

    for ($page = 1; $page <= $totalPages; $page++) {
        $pageProofs[] = ['page' => $page, 'status' => 'native_text'];
        $body = $page === $targetPage
            ? $fillerParagraph."\n\n".$targetSentence."\n\n".$fillerParagraph
            : $fillerParagraph;

        $pageBlocks[] = "[page:{$page}]\n{$body}";
    }

    $text = implode("\n\n", $pageBlocks);
    expect(mb_strlen($text, 'UTF-8'))->toBeGreaterThan(ScreeningPreviewBuilder::MAX_PREVIEW_CHARS);

    $hash = hash('sha256', $text);
    $coverageJson = pageCoverageJson($totalPages, $pageProofs);

    $manifest = FragmentManifest::build(
        subject: $subject,
        documentVersionId: 6001,
        representationId: 1001,
        text: $text,
        expectedContentHash: $hash,
        coverageManifest: $coverageJson,
    );

    expect($manifest->coverage->isComplete())->toBeTrue()
        ->and($manifest->coverage->expected)->toBe($totalPages)
        ->and($manifest->coverage->checked)->toBe($totalPages);

    $matches = $manifest->findByNeedle('Подача каждого не менее 40 м³/ч.');
    expect($matches)->toHaveCount(1);

    $targetPart = $matches[0];
    expect($targetPart->originalPage)->toBe($targetPage)
        ->and($targetPart->navigationType)->toBe(FragmentNavigationType::VerifiedOriginalPage)
        ->and($targetPart->charStart)->toBeGreaterThan(20_000)
        ->and(mb_substr($text, $targetPart->charStart, $targetPart->charEnd - $targetPart->charStart, 'UTF-8'))
        ->toBe($targetSentence);

    $locator = new FragmentLocator($manifest);
    $located = $locator->locate(
        fragmentId: $targetPart->id,
        representationId: 1001,
        contentHash: $hash,
        documentVersionId: 6001,
        subject: $subject,
        quote: 'Подача каждого не менее 40 м³/ч.',
    );

    expect($located->resolved)->toBeTrue()
        ->and($located->originalPage)->toBe($targetPage)
        ->and($located->locator()['page'])->toBe($targetPage);
});

test('AnalysisInputFragmentMetadataReader реализует FragmentMetadataReader поверх AnalysisInputRepository без его модификации', function (): void {
    $adapter = new AnalysisInputFragmentMetadataReader(new AnalysisInputRepository);

    expect($adapter)->toBeInstanceOf(FragmentMetadataReader::class);

    $reflection = new ReflectionClass($adapter);
    $property = $reflection->getProperty('repository');
    expect($property->getType()?->getName())->toBe(AnalysisInputRepository::class);
});
