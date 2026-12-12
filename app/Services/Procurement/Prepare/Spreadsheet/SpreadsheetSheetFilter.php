<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Spreadsheet;

use App\Exceptions\Procurement\Process\PolicyUnavailableException;
use App\Repositories\Procurement\Parsing\ServiceSheetDictionaryRepository;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * 2-stage Excel/ODS sheet filter:
 * Stage 1 (Visibility): excludes hidden/veryHidden sheets while recording Smeta.ru structured
 * sheets (Source, SourceObSm, SmtRes, EtalonRes, ClcRes) in hidden_structured_sheets.
 * Stage 2 (Dictionary + empty): excludes service sheets matching excel_service_sheets
 * and empty junk sheets. If no visible estimate sheets remain and non-empty Smeta.ru
 * structured sheets exist, preserves those structured sheets for extraction.
 */
final class SpreadsheetSheetFilter
{
    private const array DEFAULT_EXACT_CI = [
        'RV_DATA', 'Source', 'Sourse', 'SourceObSm', 'SourseObsm',
        'SmtRes', 'EtalonRes', 'ClcRes', 'Переменные', 'Параметры',
        'Настройки', 'Справочник', 'Индексы_служ', 'Титул',
        'Титульный лист', 'Оглавление', 'Реестр',
    ];

    private const array DEFAULT_REGEX_PATTERNS = [
        '^RV_.*$', '^Source.*$', '^Sourse.*$', '^.*Res$',
        '^Переменн.*$', '^Служебн.*$', '^Справочн.*$',
    ];

    private const array DEFAULT_SMETA_RU_SHEETS = [
        'Source', 'Sourse', 'SourceObSm', 'SourseObsm', 'SmtRes', 'EtalonRes', 'ClcRes',
    ];

    /** @var list<string> */
    private array $exactCi;

    /** @var array<string, true> */
    private array $exactCiLookup;

    /** @var list<string> */
    private array $regexPatterns;

    /** @var list<string> */
    private array $smetaRuSheets;

    /** @var array<string, true> */
    private array $smetaRuLookup;

    /**
     * @param  list<string>|null  $exactCi
     * @param  list<string>|null  $regexPatterns
     * @param  list<string>|null  $smetaRuSheets
     */
    public function __construct(
        ?array $exactCi = null,
        ?array $regexPatterns = null,
        ?array $smetaRuSheets = null,
        private readonly ServiceSheetDictionaryRepository $dictionaryReads = new ServiceSheetDictionaryRepository,
    ) {
        if ($exactCi === null || $regexPatterns === null || $smetaRuSheets === null) {
            [$dbExact, $dbRegex, $dbSmeta] = $this->loadDictionaryRules();
            $exactCi ??= $dbExact;
            $regexPatterns ??= $dbRegex;
            $smetaRuSheets ??= $dbSmeta;
        }

        $this->exactCi = $exactCi;
        $this->exactCiLookup = [];
        foreach ($this->exactCi as $name) {
            $this->exactCiLookup[mb_strtolower(trim($name), 'UTF-8')] = true;
        }

        $this->regexPatterns = array_values(array_filter(
            $regexPatterns,
            static fn (string $pattern): bool => $pattern !== '' && @preg_match('/'.$pattern.'/iu', '') !== false,
        ));

        $this->smetaRuSheets = $smetaRuSheets;
        $this->smetaRuLookup = [];
        foreach ($this->smetaRuSheets as $name) {
            $this->smetaRuLookup[mb_strtolower(trim($name), 'UTF-8')] = true;
        }
    }

    /**
     * @return array{exact_ci: list<string>, regex_patterns: list<string>, smeta_ru_sheets: list<string>}
     */
    public function exportRules(): array
    {
        return [
            'exact_ci' => $this->exactCi,
            'regex_patterns' => $this->regexPatterns,
            'smeta_ru_sheets' => $this->smetaRuSheets,
        ];
    }

    /**
     * @param  array<mixed, mixed>  $rules
     */
    public static function fromRulesArray(array $rules): self
    {
        $stringList = static function (mixed $raw): ?array {
            if (! is_array($raw)) {
                return null;
            }

            return array_values(array_filter($raw, static fn (mixed $item): bool => is_string($item) && $item !== ''));
        };

        return new self(
            exactCi: $stringList($rules['exact_ci'] ?? null) ?? self::DEFAULT_EXACT_CI,
            regexPatterns: $stringList($rules['regex_patterns'] ?? null) ?? self::DEFAULT_REGEX_PATTERNS,
            smetaRuSheets: $stringList($rules['smeta_ru_sheets'] ?? null) ?? self::DEFAULT_SMETA_RU_SHEETS,
        );
    }

    /**
     * @param  list<Worksheet>  $sheets
     * @param  callable(Worksheet): bool  $hasNonEmptyRows
     * @return array{
     *     sheets: list<Worksheet>,
     *     hidden_structured_sheets: list<string>,
     *     filtered_service_sheets: list<string>,
     *     has_smeta_ru_source_sheets: bool,
     *     preserved_smeta_ru_fallback: bool
     * }
     */
    public function filter(array $sheets, callable $hasNonEmptyRows): array
    {
        $visibleNonService = [];
        $hiddenStructured = [];
        $hiddenStructuredCandidates = [];
        $filteredService = [];

        foreach ($sheets as $sheet) {
            $title = $sheet->getTitle();
            $state = $sheet->getSheetState();
            $isHidden = $state !== Worksheet::SHEETSTATE_VISIBLE;
            $isSmetaRu = $this->isSmetaRuStructured($title);

            if ($isHidden) {
                if ($isSmetaRu) {
                    $hiddenStructured[] = $title;
                    if ($hasNonEmptyRows($sheet)) {
                        $hiddenStructuredCandidates[] = $sheet;
                    }
                } else {
                    $filteredService[] = $title;
                }

                continue;
            }

            if ($this->isServiceSheet($title)) {
                $filteredService[] = $title;
                if ($isSmetaRu && $hasNonEmptyRows($sheet)) {
                    $hiddenStructuredCandidates[] = $sheet;
                }

                continue;
            }

            if (! $hasNonEmptyRows($sheet)) {
                $filteredService[] = $title;

                continue;
            }

            $visibleNonService[] = $sheet;
        }

        $preservedFallback = false;
        if ($visibleNonService === [] && $hiddenStructuredCandidates !== []) {
            $visibleNonService = $hiddenStructuredCandidates;
            $preservedFallback = true;
        }

        return [
            'sheets' => $visibleNonService,
            'hidden_structured_sheets' => $hiddenStructured,
            'filtered_service_sheets' => $filteredService,
            'has_smeta_ru_source_sheets' => $hiddenStructured !== [],
            'preserved_smeta_ru_fallback' => $preservedFallback,
        ];
    }

    /**
     * @param  list<array{name:string,state:string}>  $headers
     * @return array{indices:non-empty-list<int>,rewrite:bool}|null
     */
    public function forConversion(array $headers): ?array
    {
        $visible = $regular = $structured = [];
        foreach ($headers as $index => $header) {
            if ($header['state'] === 'visible') {
                $visible[] = $index;
                if (! $this->isServiceSheet($header['name'])) {
                    $regular[] = $index;
                }
            }
            if ($this->isSmetaRuStructured($header['name'])) {
                $structured[] = $index;
            }
        }
        $indices = $regular ?: $structured;

        return $indices === [] ? null : ['indices' => $indices, 'rewrite' => $indices !== $visible];
    }

    public function isSmetaRuStructured(string $sheetTitle): bool
    {
        return isset($this->smetaRuLookup[mb_strtolower(trim($sheetTitle), 'UTF-8')]);
    }

    public function isServiceSheet(string $sheetTitle): bool
    {
        $normalized = mb_strtolower(trim($sheetTitle), 'UTF-8');
        if (isset($this->exactCiLookup[$normalized])) {
            return true;
        }

        foreach ($this->regexPatterns as $pattern) {
            if (@preg_match('/'.$pattern.'/iu', trim($sheetTitle)) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @return array{0: list<string>, 1: list<string>, 2: list<string>} */
    private function loadDictionaryRules(): array
    {
        if (DB::getFacadeRoot() === null) {
            return [self::DEFAULT_EXACT_CI, self::DEFAULT_REGEX_PATTERNS, self::DEFAULT_SMETA_RU_SHEETS];
        }

        try {
            $dictionary = $this->dictionaryReads->activeDictionary();

            if ($dictionary === null) {
                return [self::DEFAULT_EXACT_CI, self::DEFAULT_REGEX_PATTERNS, self::DEFAULT_SMETA_RU_SHEETS];
            }

            $entries = $this->dictionaryReads->activeEntries($dictionary);

            if ($entries->isEmpty()) {
                return [self::DEFAULT_EXACT_CI, self::DEFAULT_REGEX_PATTERNS, self::DEFAULT_SMETA_RU_SHEETS];
            }

            $exact = [];
            $regex = [];
            $smeta = [];

            foreach ($entries as $entry) {
                if (! is_string($entry->aliases)) {
                    continue;
                }
                $aliases = json_decode($entry->aliases, true);
                if (! is_array($aliases)) {
                    continue;
                }
                $stringAliases = array_values(array_filter($aliases, static fn (mixed $v): bool => is_string($v) && $v !== ''));

                if ($entry->canonical_key === 'smeta_ru_structured_data') {
                    array_push($smeta, ...$stringAliases);
                } elseif ($entry->match_mode === 'regex' || $entry->canonical_key === 'exclude_regex_patterns') {
                    array_push($regex, ...$stringAliases);
                } else {
                    array_push($exact, ...$stringAliases);
                }
            }

            return [
                $exact !== [] ? $exact : self::DEFAULT_EXACT_CI,
                $regex !== [] ? $regex : self::DEFAULT_REGEX_PATTERNS,
                $this->mergeAliases(self::DEFAULT_SMETA_RU_SHEETS, $smeta),
            ];
        } catch (QueryException $failure) {
            $sqlState = (string) $failure->getCode();
            if ($sqlState === '42P01' || str_contains($failure->getMessage(), 'does not exist')) {
                return [self::DEFAULT_EXACT_CI, self::DEFAULT_REGEX_PATTERNS, self::DEFAULT_SMETA_RU_SHEETS];
            }

            throw new PolicyUnavailableException('Unable to read excel_service_sheets dictionary from database.', previous: $failure);
        } catch (\Throwable) {
            return [self::DEFAULT_EXACT_CI, self::DEFAULT_REGEX_PATTERNS, self::DEFAULT_SMETA_RU_SHEETS];
        }
    }

    /**
     * @param  list<string>  $defaults
     * @param  list<string>  $overrides
     * @return list<string>
     */
    private function mergeAliases(array $defaults, array $overrides): array
    {
        $merged = [];
        $seen = [];
        foreach ([...$defaults, ...$overrides] as $alias) {
            $normalized = mb_strtolower(trim($alias), 'UTF-8');
            if ($normalized === '' || isset($seen[$normalized])) {
                continue;
            }
            $seen[$normalized] = true;
            $merged[] = $alias;
        }

        return $merged;
    }
}
