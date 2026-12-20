<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Intelligence\Demand;

use App\Enums\Procurement\Document\RepresentationKind;

/**
 * Формат исходного файла сметы, выводимый из `prc_documents.extension`,
 * `prc_document_representations.kind`/`meta->>'ocr_page_ratio'` и `prc_analysis_runs.analysis_track`.
 *
 * Матрица приоритетов (меньше = выше точность, согласована с ProcurementSiblingDeduplicator и S05):
 * 1: gge/xml > 2: gsfx > 3: arps > 4: xlsx/xls/xlsb/ods > 5: pdf_text > 6: pdf_ocr > 7: docx/doc/rtf > 99: unknown.
 */
enum EstimateSourceFormat: string
{
    case GgeXml = 'gge_xml';
    case Gsfx = 'gsfx';
    case Arps = 'arps';
    case Xlsx = 'xlsx';
    case PdfText = 'pdf_text';
    case PdfOcr = 'pdf_ocr';
    case Docx = 'docx';
    case Unknown = 'unknown';

    private const float SCANNED_PDF_OCR_RATIO_THRESHOLD = 0.5;

    public static function resolve(
        ?string $documentExtension,
        ?string $representationKind = null,
        ?float $ocrPageRatio = null,
        ?string $analysisTrack = null,
    ): self {
        $ext = ltrim(strtolower(trim((string) $documentExtension)), '.');

        $fromExt = match ($ext) {
            'gge', 'xml' => self::GgeXml,
            'gsfx' => self::Gsfx,
            'arps' => self::Arps,
            'xlsx', 'xls', 'xlsb', 'ods' => self::Xlsx,
            'pdf' => ($ocrPageRatio !== null && $ocrPageRatio > self::SCANNED_PDF_OCR_RATIO_THRESHOLD)
                ? self::PdfOcr
                : self::PdfText,
            'docx', 'doc', 'rtf' => self::Docx,
            default => null,
        };

        if ($fromExt !== null) {
            return $fromExt;
        }

        $reprKind = strtolower(trim((string) $representationKind));
        if ($reprKind === RepresentationKind::StructuredXml->value) {
            return self::GgeXml;
        }

        if ($reprKind === RepresentationKind::TextGrid->value) {
            return self::Xlsx;
        }

        $track = strtolower(trim((string) $analysisTrack));
        if ($track === 'track_1_native') {
            return self::GgeXml;
        }

        if ($track === 'track_2a_hybrid_excel') {
            return self::Xlsx;
        }

        if ($ocrPageRatio !== null) {
            return $ocrPageRatio > self::SCANNED_PDF_OCR_RATIO_THRESHOLD
                ? self::PdfOcr
                : self::PdfText;
        }

        return self::Unknown;
    }

    /**
     * Меньшее число означает более высокий приоритет источника истины.
     */
    public function priority(): int
    {
        return match ($this) {
            self::GgeXml => 1,
            self::Gsfx => 2,
            self::Arps => 3,
            self::Xlsx => 4,
            self::PdfText => 5,
            self::PdfOcr => 6,
            self::Docx => 7,
            self::Unknown => 99,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::GgeXml => 'GGE / XML (нативный)',
            self::Gsfx => 'GSFX (Гранд-Смета)',
            self::Arps => 'ARPS',
            self::Xlsx => 'Excel / таблица',
            self::PdfText => 'PDF (текстовый)',
            self::PdfOcr => 'PDF (скан / OCR)',
            self::Docx => 'Word / RTF',
            self::Unknown => 'Неизвестный формат',
        };
    }
}
