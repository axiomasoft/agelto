<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use App\Enums\Procurement\Document\RepresentationKind;
use App\Repositories\Llm\ParsingDictionaryRepository;

/**
 * Deterministic queue priority scorer for `prc_process_work.priority` (smaller = higher priority).
 *
 * Reads `document_priority_tokens` from `ParsingDictionaryRepository` (DB + Redis cache),
 * ordering: native XML/GSFX/GGE/ARPS (10) < spreadsheets & digital PDFs with estimate/KS-2/VOR
 * cues (20..28) < TZ cues (33..37) < generic spreadsheets/PDFs (50..58) < DOCX/non-estimates (80).
 */
final readonly class DocumentPriorityScorer
{
    public const int PRIORITY_NATIVE = 10;

    public const int PRIORITY_HIGH_ESTIMATE_SPREADSHEET = 20;

    public const int PRIORITY_HIGH_ESTIMATE_DIGITAL_PDF = 24;

    public const int PRIORITY_HIGH_ESTIMATE_SCANNED_PDF = 28;

    public const int PRIORITY_TZ_SPREADSHEET = 33;

    public const int PRIORITY_TZ_DIGITAL_PDF = 35;

    public const int PRIORITY_TZ_SCANNED_PDF = 37;

    public const int PRIORITY_GENERIC_SPREADSHEET = 50;

    public const int PRIORITY_GENERIC_DIGITAL_PDF = 54;

    public const int PRIORITY_GENERIC_SCANNED_PDF = 58;

    public const int PRIORITY_LOW_NON_ESTIMATE = 80;

    /** @var list<string> */
    private const array DEFAULT_HIGH_TOKENS = [
        'смет', 'лср', 'бим', 'рим', 'кс-2', 'кс-3', 'кс2', 'кс3',
        'вор', 'кац', 'конъюнктур', 'ссрсс', 'объектная', 'дефект',
        'расчет стоимости', 'сводный', 'локальн',
    ];

    // Сокращения в именах файлов могут соседствовать с цифрами и подчёркиванием.
    // Вхождения внутри слов «договор», «пример», «квалификация» не описывают тип документа.
    private const array ABBREVIATIONS = ['вор', 'рим', 'бим', 'кац', 'лср'];

    /** @var list<string> */
    private const array DEFAULT_LOW_TOKENS = [
        'контракт', 'договор', 'протокол', 'извещение', 'инструкция',
        'заявка', 'требования', 'устав', 'аоср', 'пояснительная', 'проект контракта',
    ];

    /** @var list<string> */
    private const array TZ_TOKENS = [
        'техническое задание', 'техзадание', 'тех. задание', 'тех задание',
    ];

    public function __construct(private ?ParsingDictionaryRepository $dictionaries = null) {}

    /** @return array{highTokens:list<string>, lowTokens:list<string>, abbreviationPattern:?string} */
    public function priorityRules(): array
    {
        [$high, $low] = $this->priorityTokens();
        // В выражение попадают только известные литералы. Значения из словаря ищем как подстроки.
        $abbreviations = array_intersect(self::ABBREVIATIONS, $high);

        return [
            'highTokens' => array_values(array_diff($high, $abbreviations)),
            'lowTokens' => $low,
            'abbreviationPattern' => $abbreviations === [] ? null
                : '(^|[^[:alpha:]])('.implode('|', $abbreviations).')([^[:alpha:]]|$)',
        ];
    }

    public function score(
        string $representationKind,
        ?string $extension,
        string $title,
        ?float $ocrPageRatio = null,
        ?string $documentKind = null,
    ): int {
        $explicit = ltrim(trim((string) $extension), '.');
        $ext = strtolower($explicit === '' ? pathinfo(trim($title), PATHINFO_EXTENSION) : $explicit);

        if ($representationKind === RepresentationKind::StructuredXml->value
            || in_array($ext, ['gge', 'xml', 'gsfx', 'arps'], true)) {
            return self::PRIORITY_NATIVE;
        }

        if (in_array($ext, ['docx', 'doc', 'rtf'], true)) {
            return self::PRIORITY_LOW_NON_ESTIMATE;
        }

        $haystack = mb_strtolower(trim($title.' '.($documentKind ?? '')), 'UTF-8');
        $tokens = $this->priorityRules();

        $isSpreadsheet = $representationKind === RepresentationKind::TextGrid->value
            || in_array($ext, ['xlsx', 'xls', 'xlsb', 'ods'], true);
        $isScannedPdf = $ext === 'pdf' && $ocrPageRatio !== null && $ocrPageRatio > 0.5;

        $contains = static fn (string $token): bool => str_contains($haystack, $token);
        if (array_any($tokens['highTokens'], $contains)
            || ($tokens['abbreviationPattern'] !== null && preg_match('/'.$tokens['abbreviationPattern'].'/u', $haystack) === 1)) {
            if ($isSpreadsheet) {
                return self::PRIORITY_HIGH_ESTIMATE_SPREADSHEET;
            }

            return $isScannedPdf ? self::PRIORITY_HIGH_ESTIMATE_SCANNED_PDF : self::PRIORITY_HIGH_ESTIMATE_DIGITAL_PDF;
        }
        if (array_any($tokens['lowTokens'], $contains)) {
            return self::PRIORITY_LOW_NON_ESTIMATE;
        }

        if ($this->matchesTzCue($haystack)) {
            if ($isSpreadsheet) {
                return self::PRIORITY_TZ_SPREADSHEET;
            }

            return $isScannedPdf ? self::PRIORITY_TZ_SCANNED_PDF : self::PRIORITY_TZ_DIGITAL_PDF;
        }

        if ($isSpreadsheet) {
            return self::PRIORITY_GENERIC_SPREADSHEET;
        }

        return $isScannedPdf ? self::PRIORITY_GENERIC_SCANNED_PDF : self::PRIORITY_GENERIC_DIGITAL_PDF;
    }

    private function matchesTzCue(string $haystack): bool
    {
        foreach (self::TZ_TOKENS as $token) {
            if (str_contains($haystack, $token)) {
                return true;
            }
        }

        return preg_match('/(?:^|[\s._\-\(\[])(?:тз|tz)(?:$|[\s._\-\)\]])/u', $haystack) === 1;
    }

    /** @return array{0: list<string>, 1: list<string>} */
    public function priorityTokens(): array
    {
        try {
            $repo = $this->dictionaries ?? app(ParsingDictionaryRepository::class);
            $map = $repo->aliasesMap('document_priority_tokens');
            $high = $this->normalizeTokenList($map['high_priority_estimate'] ?? []);
            $low = $this->normalizeTokenList($map['low_priority_non_estimate'] ?? []);

            return [
                $high !== [] ? $high : self::DEFAULT_HIGH_TOKENS,
                $low !== [] ? $low : self::DEFAULT_LOW_TOKENS,
            ];
        } catch (\Throwable) {
            return [self::DEFAULT_HIGH_TOKENS, self::DEFAULT_LOW_TOKENS];
        }
    }

    /**
     * @param  list<string>  $tokens
     * @return list<string>
     */
    private function normalizeTokenList(array $tokens): array
    {
        $normalized = [];
        foreach ($tokens as $token) {
            $clean = mb_strtolower(trim($token), 'UTF-8');
            if ($clean !== '') {
                $normalized[] = $clean;
            }
        }

        return $normalized;
    }
}
