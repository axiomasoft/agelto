<?php

declare(strict_types=1);

namespace Tests\Support\Documents;

use App\Enums\Procurement\Document\DocumentFormat;
use App\Enums\Procurement\Document\PreparationResult;
use App\Services\Procurement\Prepare\Strategies\ArchiveStrategy;
use App\Services\Procurement\Prepare\Strategies\GsfxStrategy;
use App\Services\Procurement\Prepare\Strategies\ImageStrategy;
use App\Services\Procurement\Prepare\Strategies\NativeEstimateStrategy;
use App\Services\Procurement\Prepare\Strategies\PassthroughStrategy;
use App\Services\Procurement\Prepare\Strategies\ScanStrategy;
use App\Services\Procurement\Prepare\Strategies\SpreadsheetStrategy;
use App\Services\Procurement\Prepare\Strategies\WordStrategy;

final class DocumentFormatContract
{
    /**
     * Единственный test-side шаблон расширения registry. Новый DocumentFormat обязан появиться
     * здесь с валидным MIME, terminal mismatch и точным handler/result до production-кода.
     *
     * @return array<string, array{extensions: list<string>, mimes: list<string>, strategy: class-string, result: PreparationResult, mismatch: string}>
     */
    public static function cases(): array
    {
        return [
            DocumentFormat::Text->value => self::entry(['txt', 'csv', 'tsv'], ['text/plain', 'text/csv', 'application/csv', 'text/tab-separated-values'], PassthroughStrategy::class, 'application/pdf'),
            DocumentFormat::Pdf->value => self::entry(['pdf'], ['application/pdf'], ScanStrategy::class, 'text/plain'),
            DocumentFormat::Xls->value => self::entry(['xls'], ['application/vnd.ms-excel', 'application/CDFV2', 'application/x-ole-storage', 'application/octet-stream'], SpreadsheetStrategy::class, 'application/pdf'),
            DocumentFormat::Xlsx->value => self::entry(['xlsx'], ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'], SpreadsheetStrategy::class, 'application/pdf'),
            DocumentFormat::Xlsb->value => self::entry(['xlsb'], ['application/vnd.ms-excel.sheet.binary.macroenabled.12', 'application/zip'], SpreadsheetStrategy::class, 'application/pdf'),
            DocumentFormat::Ods->value => self::entry(['ods'], ['application/vnd.oasis.opendocument.spreadsheet', 'application/zip'], SpreadsheetStrategy::class, 'application/pdf'),
            DocumentFormat::Doc->value => self::entry(['doc'], ['application/msword', 'application/CDFV2', 'application/x-ole-storage', 'application/octet-stream'], WordStrategy::class, 'application/pdf'),
            DocumentFormat::Docx->value => self::entry(['docx'], ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'], WordStrategy::class, 'application/pdf'),
            DocumentFormat::Rtf->value => self::entry(['rtf'], ['application/rtf', 'text/rtf'], WordStrategy::class, 'application/pdf'),
            DocumentFormat::Odt->value => self::entry(['odt'], ['application/vnd.oasis.opendocument.text', 'application/zip'], WordStrategy::class, 'application/pdf'),
            DocumentFormat::Png->value => self::entry(['png'], ['image/png'], ImageStrategy::class, 'image/jpeg'),
            DocumentFormat::Jpeg->value => self::entry(['jpg', 'jpeg'], ['image/jpeg'], ImageStrategy::class, 'image/png'),
            DocumentFormat::Tiff->value => self::entry(['tif', 'tiff'], ['image/tiff'], ImageStrategy::class, 'image/png'),
            DocumentFormat::Bmp->value => self::entry(['bmp'], ['image/bmp', 'image/x-ms-bmp'], ImageStrategy::class, 'image/png'),
            DocumentFormat::Webp->value => self::entry(['webp'], ['image/webp'], ImageStrategy::class, 'image/png'),
            DocumentFormat::Gsfx->value => self::entry(['gsfx'], ['application/zip'], GsfxStrategy::class, 'application/pdf'),
            DocumentFormat::Gge->value => self::entry(['gge'], ['application/xml', 'text/xml', 'text/plain', 'application/octet-stream'], NativeEstimateStrategy::class, 'application/pdf'),
            DocumentFormat::Xml->value => self::entry(['xml'], ['application/xml', 'text/xml', 'text/plain', 'application/octet-stream'], NativeEstimateStrategy::class, 'application/pdf'),
            DocumentFormat::Arps->value => self::entry(['arps'], ['text/plain', 'application/octet-stream'], NativeEstimateStrategy::class, 'application/pdf'),
            DocumentFormat::Zip->value => self::entry(['zip'], ['application/zip'], ArchiveStrategy::class, 'application/pdf', PreparationResult::ExpandedContainer),
            DocumentFormat::SevenZip->value => self::entry(['7z'], ['application/x-7z-compressed'], ArchiveStrategy::class, 'application/zip', PreparationResult::ExpandedContainer),
            DocumentFormat::Rar->value => self::entry(['rar'], ['application/vnd.rar', 'application/x-rar', 'application/x-rar-compressed'], ArchiveStrategy::class, 'application/zip', PreparationResult::ExpandedContainer),
        ];
    }

    /** @param list<string> $extensions @param list<string> $mimes */
    private static function entry(array $extensions, array $mimes, string $strategy, string $mismatch, PreparationResult $result = PreparationResult::ReadyForScreening): array
    {
        return compact('extensions', 'mimes', 'strategy', 'result', 'mismatch');
    }
}
