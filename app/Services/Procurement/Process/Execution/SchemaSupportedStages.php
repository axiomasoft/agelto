<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Execution;

use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;

/**
 * Поддерживаемые stage/owner tuples. Набор обязан совпадать со stage CHECK
 * work/intents/reservations/handler_holds и owner tuple CHECK. Это не HandlerActivation: наличие
 * tuple не активирует handler. Unsupported stage отвергается до INSERT, а не хранится с NULL owner.
 */
final class SchemaSupportedStages
{
    /** @var array<string, array{column: string, subject: SubjectKind, alternate_subject?: SubjectKind}> */
    private const array OWNERS = [
        StageCode::Listing->value => ['column' => 'crawl_block_id', 'subject' => SubjectKind::CrawlBlock],
        StageCode::Detail->value => ['column' => 'procurement_id', 'subject' => SubjectKind::Procurement],
        StageCode::StatusRefresh->value => ['column' => 'procurement_id', 'subject' => SubjectKind::Procurement],
        StageCode::Download->value => ['column' => 'document_id', 'subject' => SubjectKind::Document],
        StageCode::Prepare->value => ['column' => 'document_version_id', 'subject' => SubjectKind::DocumentVersion],
        StageCode::Screening->value => ['column' => 'document_version_id', 'subject' => SubjectKind::DocumentVersion],
        StageCode::Extraction->value => ['column' => 'analysis_window_id', 'subject' => SubjectKind::AnalysisWindow, 'alternate_subject' => SubjectKind::AnalysisRun],
        StageCode::Publication->value => ['column' => 'analysis_run_id', 'subject' => SubjectKind::AnalysisRun],
    ];

    /** Все concrete owner columns work: ровно одна непустая на строку. */
    public const array OWNER_COLUMNS = [
        'crawl_block_id', 'procurement_id', 'document_id', 'document_version_id', 'analysis_window_id', 'analysis_run_id',
    ];

    /** @return list<StageCode> */
    public static function stages(): array
    {
        return array_map(static fn (string $stage): StageCode => StageCode::from($stage), array_keys(self::OWNERS));
    }

    public static function supports(StageCode $stage): bool
    {
        return in_array($stage, self::stages(), true);
    }

    /** Отвергает unsupported stage до любой записи authority/work. */
    public static function ensureSupported(StageCode $stage): void
    {
        // Schema membership assertion only; this never selects or activates a handler.
        self::supports($stage) ?: throw new \InvalidArgumentException('Stage is not schema-supported: '.$stage->value);
    }

    public static function ownerColumn(StageCode $stage, ?WorkInput $input = null): string
    {
        return $input instanceof DocumentExtractionInput ? 'analysis_run_id' : self::owner($stage)['column'];
    }

    public static function subject(StageCode $stage, ?WorkInput $input = null): SubjectKind
    {
        return $input instanceof DocumentExtractionInput ? SubjectKind::AnalysisRun : self::owner($stage)['subject'];
    }

    public static function ensureOwner(StageCode $stage, SubjectKind $kind): void
    {
        $owner = self::owner($stage);
        if ($kind !== $owner['subject'] && $kind !== ($owner['alternate_subject'] ?? null)) {
            throw new \InvalidArgumentException('Intent subject does not belong to the stage owner table.');
        }
    }

    /** @return array{column: string, subject: SubjectKind, alternate_subject?: SubjectKind} */
    private static function owner(StageCode $stage): array
    {
        return self::OWNERS[$stage->value];
    }
}
