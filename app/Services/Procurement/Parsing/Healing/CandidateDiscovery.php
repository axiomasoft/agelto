<?php

declare(strict_types=1);

namespace App\Services\Procurement\Parsing\Healing;

use App\Dto\Procurement\Parsing\Rules\ListingRuleSetDto;
use App\Enums\Procurement\Parsing\ParsingFormat;
use App\Enums\Procurement\Platform\CardTab;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Services\Procurement\Parsing\Validation\ParsingRuleValidator;
use App\Services\Procurement\Platform\Contracts\DomExtractor;
use App\Services\Procurement\Platform\Contracts\TabularReader;
use DOMElement;
use DOMNode;
use DOMNodeList;
use DOMXPath;

/**
 * Finds new selectors or CSV header aliases on a sample page whose layout broke the active rules.
 *
 * Heuristics anchor on stable page markers (filestore links, the time-zone span in the event
 * journal, known static labels, CSV header similarity) and prepend what they find to the
 * existing chains, so the old selectors stay as fallbacks. The caller verifies the result.
 */
final class CandidateDiscovery
{
    /**
     * Известные статические метки интерфейса площадки (никогда не пользовательский текст закупки).
     */
    private const array KNOWN_STATIC_LABELS = [
        'Идентификационный код закупки (ИКЗ)',
        'Наименование электронной площадки',
        'Способ определения поставщика',
        'Начальная (максимальная) цена контракта',
        'Дата и время окончания срока подачи заявок',
    ];

    public function __construct(
        private readonly ParsingRuleValidator $validator,
        private readonly DomExtractor $domExtractor,
        private readonly TabularReader $tabularReader,
    ) {}

    /**
     * @param  array<string, mixed>  $rules
     * @param  string|null  $part  documents, event-journal (events) or common-info (dom); null tries all three
     */
    public function detail(array &$rules, string $html, ?string $part): bool
    {
        $xpath = $this->domExtractor->loadHtml($html);

        return match ($part) {
            CardTab::Documents->value => $this->documents($rules, $xpath),
            CardTab::EventJournal->value, 'events' => $this->eventJournal($rules, $xpath),
            CardTab::CommonInfo->value, 'dom' => $this->commonInfo($rules, $xpath),
            default => $this->any([
                $this->documents($rules, $xpath),
                $this->eventJournal($rules, $xpath),
                $this->commonInfo($rules, $xpath),
            ]),
        };
    }

    /** @param list<bool> $changes evaluated eagerly so every part gets its chance */
    private function any(array $changes): bool
    {
        return in_array(true, $changes, true);
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    private function documents(array &$rules, DOMXPath $xpath): bool
    {
        $links = $xpath->query('//a[contains(@href, "filestore")]');
        if (! $links instanceof DOMNodeList || $links->length === 0) {
            return false;
        }

        $firstLink = $links->item(0);
        if (! $firstLink instanceof DOMElement) {
            return false;
        }

        $itemNode = $this->findRepeatingItemAncestor($firstLink);
        if ($itemNode === null) {
            return false;
        }

        $containerNode = $itemNode->parentNode instanceof DOMElement ? $itemNode->parentNode : null;
        if ($containerNode !== null && strtolower($containerNode->tagName) === 'tbody' && $containerNode->parentNode instanceof DOMElement) {
            $containerNode = $containerNode->parentNode;
        }

        $containerSelector = $containerNode !== null ? $this->buildElementSelector($containerNode) : null;
        $itemSelector = $this->buildElementSelector($itemNode);
        if ($itemSelector === '') {
            return false;
        }
        $titleSelector = $firstLink->parentNode instanceof DOMElement && strtolower($firstLink->parentNode->tagName) === 'span'
            ? 'span > a[href*="filestore"]'
            : 'a[href*="filestore"]';
        $urlSelector = 'a[href*="filestore"]';

        if (! isset($rules['documents']) || ! is_array($rules['documents'])) {
            $rules['documents'] = [];
        }

        /** @var array<string, mixed> $docs */
        $docs = $rules['documents'];
        $changed = false;

        if ($containerSelector !== null && $this->prependSelector($docs, 'container_selectors', $containerSelector)) {
            $changed = true;
        }
        if ($this->prependSelector($docs, 'item_selectors', $itemSelector)) {
            $changed = true;
        }
        if ($this->prependSelector($docs, 'title_selectors', $titleSelector)) {
            $changed = true;
        }
        if ($this->prependSelector($docs, 'url_selectors', $urlSelector)) {
            $changed = true;
        }

        $rules['documents'] = $docs;

        return $changed;
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    private function eventJournal(array &$rules, DOMXPath $xpath): bool
    {
        $tzNodes = $xpath->query('//span[contains(concat(" ", normalize-space(@class), " "), " timeZoneName ")]');
        if (! $tzNodes instanceof DOMNodeList || $tzNodes->length === 0) {
            return false;
        }

        $tzSpan = $tzNodes->item(0);
        if (! $tzSpan instanceof DOMElement) {
            return false;
        }

        $tableNode = $this->findAncestorByTag($tzSpan, 'table');
        if ($tableNode === null) {
            return false;
        }

        $tableSelector = $this->buildElementSelector($tableNode);
        if ($tableSelector === '') {
            return false;
        }
        $rowSelector = $tableSelector.' tbody tr';

        $tdNode = $this->findAncestorByTag($tzSpan, 'td');
        $trNode = $this->findAncestorByTag($tzSpan, 'tr');

        $dateSelector = 'td span.timeZoneName';
        $descriptionSelector = 'td:nth-child(2)';

        if ($trNode !== null && $tdNode !== null) {
            $tdIndex = 0;
            $tdCount = 0;
            foreach ($trNode->childNodes as $child) {
                if ($child instanceof DOMElement && strtolower($child->tagName) === 'td') {
                    $tdCount++;
                    if ($child->isSameNode($tdNode)) {
                        $tdIndex = $tdCount;
                    }
                }
            }

            if ($tdIndex > 0) {
                $dateSelector = sprintf('td:nth-child(%d)', $tdIndex);
                $descIndex = $tdIndex === 1 && $tdCount >= 2 ? 2 : ($tdIndex > 1 ? 1 : 2);
                $descriptionSelector = sprintf('td:nth-child(%d)', $descIndex);
            }
        }

        if (! isset($rules['event_journal']) || ! is_array($rules['event_journal'])) {
            $rules['event_journal'] = [];
        }

        /** @var array<string, mixed> $journal */
        $journal = $rules['event_journal'];
        $changed = false;
        if ($this->prependSelector($journal, 'row_selectors', $rowSelector)) {
            $changed = true;
        }
        if ($this->prependSelector($journal, 'date_selectors', $dateSelector)) {
            $changed = true;
        }
        if ($this->prependSelector($journal, 'description_selectors', $descriptionSelector)) {
            $changed = true;
        }

        $rules['event_journal'] = $journal;

        return $changed;
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    private function commonInfo(array &$rules, DOMXPath $xpath): bool
    {
        $matchedLabelNode = null;

        foreach (self::KNOWN_STATIC_LABELS as $staticLabel) {
            $nodes = $xpath->query(sprintf('//*[not(*) and contains(normalize-space(.), "%s")]', $staticLabel));
            if ($nodes instanceof DOMNodeList && $nodes->length > 0) {
                $candidate = $nodes->item(0);
                if ($candidate instanceof DOMElement) {
                    $matchedLabelNode = $candidate;
                    break;
                }
            }
        }

        if ($matchedLabelNode === null) {
            return false;
        }

        $rowNode = $matchedLabelNode->parentNode instanceof DOMElement ? $matchedLabelNode->parentNode : null;
        if ($rowNode === null) {
            return false;
        }

        $valueNode = $this->findSiblingElement($matchedLabelNode);
        if ($valueNode === null && $rowNode->parentNode instanceof DOMElement) {
            $parentRow = $rowNode->parentNode;
            $sibling = $this->findSiblingElement($rowNode);
            if ($sibling !== null) {
                $rowNode = $parentRow;
                $valueNode = $sibling;
            }
        }

        if ($valueNode === null) {
            return false;
        }

        $sectionNode = $rowNode->parentNode instanceof DOMElement ? $rowNode->parentNode : null;

        if (! isset($rules['dom']) || ! is_array($rules['dom'])) {
            $rules['dom'] = [];
        }

        /** @var array<string, mixed> $dom */
        $dom = $rules['dom'];
        $changed = false;

        if ($this->prependSelector($dom, 'field_rows_selectors', $this->buildElementSelector($rowNode))) {
            $changed = true;
        }
        if ($this->prependSelector($dom, 'label_selectors', $this->buildElementSelector($matchedLabelNode))) {
            $changed = true;
        }
        if ($this->prependSelector($dom, 'value_selectors', $this->buildElementSelector($valueNode))) {
            $changed = true;
        }

        if ($sectionNode !== null) {
            if (! isset($dom['section_selectors']) || ! is_array($dom['section_selectors'])) {
                $dom['section_selectors'] = [];
            }
            /** @var array<string, mixed> $sections */
            $sections = $dom['section_selectors'];
            if ($this->prependSelector($sections, 'common_info', $this->buildElementSelector($sectionNode))) {
                $changed = true;
            }
            $dom['section_selectors'] = $sections;
        }

        $rules['dom'] = $dom;

        return $changed;
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    public function listing(array &$rules, string $brokenSample): bool
    {
        if (($rules['format'] ?? null) !== ParsingFormat::Csv->value) {
            return false;
        }

        if (! isset($rules['csv_dialect']) || ! is_array($rules['csv_dialect']) || ! isset($rules['columns']) || ! is_array($rules['columns'])) {
            return false;
        }

        $dto = $this->validator->hydrateDto(StageCode::Listing, $rules);
        if (! $dto instanceof ListingRuleSetDto || $dto->csvDialect === null) {
            return false;
        }

        $table = $this->tabularReader->read($brokenSample, $dto->csvDialect);
        $headers = $table['headers'];
        if ($headers === []) {
            return false;
        }

        $columns = $rules['columns']['columns'] ?? null;
        if (! is_array($columns)) {
            return false;
        }

        $changed = false;
        foreach ($columns as $idx => $column) {
            if (! is_array($column)) {
                continue;
            }
            $aliases = $column['header_aliases'] ?? [];
            if (! is_array($aliases)) {
                continue;
            }

            $stringAliases = array_values(array_filter(
                $aliases,
                static fn (mixed $alias): bool => is_string($alias) && trim($alias) !== '',
            ));
            $exactNormalizedAliases = array_map(
                static fn (string $alias): string => mb_strtolower(trim($alias)),
                $stringAliases,
            );
            $looseNormalizedAliases = array_map(
                fn (string $alias): string => $this->normalizeHeaderLoose($alias),
                $stringAliases,
            );

            foreach ($headers as $header) {
                $exact = mb_strtolower(trim($header));
                if (in_array($exact, $exactNormalizedAliases, true)) {
                    continue;
                }

                $loose = $this->normalizeHeaderLoose($header);
                if ($loose !== '' && in_array($loose, $looseNormalizedAliases, true)) {
                    $stringAliases[] = trim($header);
                    $column['header_aliases'] = array_values(array_unique($stringAliases));
                    $columns[$idx] = $column;
                    $changed = true;
                    break;
                }
            }
        }

        if ($changed) {
            $rules['columns']['columns'] = $columns;
        }

        return $changed;
    }

    private function normalizeHeaderLoose(string $header): string
    {
        $cleaned = str_replace(["\u{00A0}", "\t", "\r", "\n"], ' ', $header);
        $cleaned = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/\s+/u', ' ', $cleaned) ?? $cleaned;

        return mb_strtolower(trim($cleaned));
    }

    /**
     * @param  array<string, mixed>  $container
     */
    private function prependSelector(array &$container, string $key, string $selector): bool
    {
        if ($selector === '') {
            return false;
        }
        $existing = $container[$key] ?? [];
        if (! is_array($existing)) {
            $existing = [];
        }

        if (isset($existing[0]) && $existing[0] === $selector) {
            return false;
        }

        $updated = [$selector];
        foreach ($existing as $item) {
            if (is_string($item) && $item !== $selector) {
                $updated[] = $item;
            }
        }

        $container[$key] = $updated;

        return true;
    }

    private function findRepeatingItemAncestor(DOMElement $node): ?DOMElement
    {
        $current = $node->parentNode;
        while ($current instanceof DOMElement) {
            $tag = strtolower($current->tagName);
            if (in_array($tag, ['tr', 'li', 'div', 'section', 'article'], true)) {
                $parent = $current->parentNode;
                if ($parent instanceof DOMElement) {
                    $sameTagCount = 0;
                    foreach ($parent->childNodes as $sibling) {
                        if ($sibling instanceof DOMElement && strtolower($sibling->tagName) === $tag) {
                            $sameTagCount++;
                        }
                    }
                    if ($sameTagCount >= 2 || ($current->hasAttribute('class') && trim($current->getAttribute('class')) !== '')) {
                        return $current;
                    }
                }
            }
            $current = $current->parentNode;
        }

        return null;
    }

    private function findAncestorByTag(DOMNode $node, string $tagName): ?DOMElement
    {
        $target = strtolower($tagName);
        $current = $node->parentNode;
        while ($current instanceof DOMElement) {
            if (strtolower($current->tagName) === $target) {
                return $current;
            }
            $current = $current->parentNode;
        }

        return null;
    }

    private function findSiblingElement(DOMElement $element): ?DOMElement
    {
        $next = $element->nextSibling;
        while ($next !== null) {
            if ($next instanceof DOMElement) {
                return $next;
            }
            $next = $next->nextSibling;
        }

        return null;
    }

    private function buildElementSelector(DOMElement $element): string
    {
        $tag = strtolower($element->tagName);
        $id = trim($element->getAttribute('id'));
        if ($id !== '' && preg_match('/^[A-Za-z_-][A-Za-z0-9_-]*$/', $id) === 1 && preg_match('/\d{4,}$/', $id) !== 1) {
            return $tag.'#'.$id;
        }

        $classAttr = trim($element->getAttribute('class'));
        if ($classAttr !== '') {
            $classes = preg_split('/\s+/', $classAttr) ?: [];
            $validClasses = array_values(array_filter(
                $classes,
                static fn (string $c): bool => $c !== '' && preg_match('/^[A-Za-z_-][A-Za-z0-9_-]*$/', $c) === 1,
            ));

            if ($validClasses !== []) {
                return $tag.'.'.implode('.', array_slice($validClasses, 0, 2));
            }
        }

        return '';
    }
}
