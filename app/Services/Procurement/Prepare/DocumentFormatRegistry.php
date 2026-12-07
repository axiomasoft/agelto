<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare;

use App\Enums\Procurement\Document\DocumentFormat;
use App\Enums\Procurement\Document\PreparationResult;
use App\Services\Procurement\Prepare\Strategies\ArchiveStrategy;
use App\Services\Procurement\Prepare\Strategies\GsfxStrategy;
use App\Services\Procurement\Prepare\Strategies\ImageStrategy;
use App\Services\Procurement\Prepare\Strategies\NativeEstimateStrategy;
use App\Services\Procurement\Prepare\Strategies\PreparationStrategy;
use App\Services\Procurement\Prepare\Strategies\ScanStrategy;
use App\Services\Procurement\Prepare\Strategies\SpreadsheetStrategy;
use App\Services\Procurement\Prepare\Strategies\WordStrategy;

final class DocumentFormatRegistry
{
    /** @return array{format: DocumentFormat, mimes: list<string>, strategy: class-string<PreparationStrategy>, result: PreparationResult}|null */
    public function forExtension(string $extension): ?array
    {
        return match ($extension) {
            'pdf' => $this->entry(DocumentFormat::Pdf, ['application/pdf'], ScanStrategy::class),
            'xls' => $this->entry(DocumentFormat::Xls, ['application/vnd.ms-excel', 'application/CDFV2', 'application/x-ole-storage', 'application/octet-stream'], SpreadsheetStrategy::class),
            'xlsx' => $this->entry(DocumentFormat::Xlsx, ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'], SpreadsheetStrategy::class),
            'xlsb' => $this->entry(DocumentFormat::Xlsb, ['application/vnd.ms-excel.sheet.binary.macroenabled.12', 'application/zip'], SpreadsheetStrategy::class),
            'ods' => $this->entry(DocumentFormat::Ods, ['application/vnd.oasis.opendocument.spreadsheet', 'application/zip'], SpreadsheetStrategy::class),
            'doc' => $this->entry(DocumentFormat::Doc, ['application/msword', 'application/CDFV2', 'application/x-ole-storage', 'application/octet-stream'], WordStrategy::class),
            'docx' => $this->entry(DocumentFormat::Docx, ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'], WordStrategy::class),
            'rtf' => $this->entry(DocumentFormat::Rtf, ['application/rtf', 'text/rtf'], WordStrategy::class),
            'odt' => $this->entry(DocumentFormat::Odt, ['application/vnd.oasis.opendocument.text', 'application/zip'], WordStrategy::class),
            'png' => $this->entry(DocumentFormat::Png, ['image/png'], ImageStrategy::class),
            'jpg', 'jpeg' => $this->entry(DocumentFormat::Jpeg, ['image/jpeg'], ImageStrategy::class),
            'tif', 'tiff' => $this->entry(DocumentFormat::Tiff, ['image/tiff'], ImageStrategy::class),
            'bmp' => $this->entry(DocumentFormat::Bmp, ['image/bmp', 'image/x-ms-bmp'], ImageStrategy::class),
            'webp' => $this->entry(DocumentFormat::Webp, ['image/webp'], ImageStrategy::class),
            'gsfx' => $this->entry(DocumentFormat::Gsfx, ['application/zip'], GsfxStrategy::class),
            'gge' => $this->entry(DocumentFormat::Gge, ['application/xml', 'text/xml', 'text/plain', 'application/octet-stream'], NativeEstimateStrategy::class),
            'xml' => $this->entry(DocumentFormat::Xml, ['application/xml', 'text/xml', 'text/plain', 'application/octet-stream'], NativeEstimateStrategy::class),
            'arps' => $this->entry(DocumentFormat::Arps, ['text/plain', 'application/octet-stream'], NativeEstimateStrategy::class),
            'zip' => $this->entry(DocumentFormat::Zip, ['application/zip'], ArchiveStrategy::class, PreparationResult::ExpandedContainer),
            '7z' => $this->entry(DocumentFormat::SevenZip, ['application/x-7z-compressed'], ArchiveStrategy::class, PreparationResult::ExpandedContainer),
            'rar' => $this->entry(DocumentFormat::Rar, ['application/vnd.rar', 'application/x-rar', 'application/x-rar-compressed'], ArchiveStrategy::class, PreparationResult::ExpandedContainer),
            default => null,
        };
    }

    /**
     * @param  list<string>  $mimes
     * @param  class-string<PreparationStrategy>  $strategy
     * @return array{format: DocumentFormat, mimes: list<string>, strategy: class-string<PreparationStrategy>, result: PreparationResult}
     */
    private function entry(DocumentFormat $format, array $mimes, string $strategy, PreparationResult $result = PreparationResult::ReadyForScreening): array
    {
        return [
            'format' => $format,
            'mimes' => $mimes,
            'strategy' => $strategy,
            'result' => $result,
        ];
    }
}
