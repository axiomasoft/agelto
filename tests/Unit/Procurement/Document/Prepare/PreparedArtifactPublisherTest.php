<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\PrepareReservations;
use App\Dto\Procurement\Document\Prepare\PrepareSource;
use App\Dto\Procurement\Document\Storage\BlobReference;
use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Document\StoragePhase;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Prepare\ToolUnavailable;
use App\Services\Procurement\Prepare\PreparedArtifactPublisher;
use App\Settings\DocumentAcquisitionSettings;
use Tests\Support\ProcessCore\ToolContext;

test('публикация текста после конвертации проверяет покрытие до записи артефакта', function (bool $complete, PreparePage ...$pages): void {
    $settings = (new ReflectionClass(DocumentAcquisitionSettings::class))->newInstanceWithoutConstructor();
    $settings->prepare_artifact_max_bytes = 1024;
    app()->instance(DocumentAcquisitionSettings::class, $settings);

    $source = new PrepareSource(
        new DocumentHead(1, 1, 2),
        new BlobReference(ProcessUuid::random(), ProcessUuid::random(), ContentHash::of('docx'), 'local', 'documents/source', 4),
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    );
    $reservation = new StorageReservationRequest(ProcessUuid::random(), ProcessUuid::random(), ProcessUuid::random(), 1, 1024, StoragePhase::Prepare, 'local');
    // Истёкший срок останавливает полностью покрытый документ на границе записи без обращения к хранилищу.
    $publish = fn () => app(PreparedArtifactPublisher::class)->publishString(
        source: $source,
        reservations: new PrepareReservations($reservation, $reservation, $reservation),
        execution: ToolContext::make(),
        deadline: 0.0,
        content: "[page:1]\nТекст\n[page:2]\n\n",
        kind: RepresentationKind::Text,
        mime: 'text/plain',
        coverageUnit: CoverageUnit::Page,
        coverageTotal: 2,
        pageCount: 2,
        pages: array_values($pages),
    );

    if ($complete) {
        expect($publish)->toThrow(ToolUnavailable::class, 'prepare_persistence_deadline');

        return;
    }

    expect($publish())->toEqual(new StageBlocked(BlockedReason::DocumentQuality));
})->with([
    'OCR не распознал вторую страницу' => [false, new PreparePage(1, PageTextStatus::NativeText), new PreparePage(2, PageTextStatus::Unrecognized)],
    'пропущена вторая страница' => [false, new PreparePage(1, PageTextStatus::NativeText)],
    'повтор номера страницы' => [false, new PreparePage(1, PageTextStatus::NativeText), new PreparePage(1, PageTextStatus::OcrText)],
    'нет данных о страницах' => [false],
    'пустота второй страницы доказана' => [true, new PreparePage(1, PageTextStatus::OcrText), new PreparePage(2, PageTextStatus::ProvedBlank, 'white raster')],
]);
