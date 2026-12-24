<?php

declare(strict_types=1);

namespace App\Services\Platforms\Eis\Card;

use App\Dto\Platforms\Eis\EisPolicy;
use App\Dto\Procurement\Details\DocumentData;
use App\Dto\Procurement\Details\DocumentsSnapshot;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Parsing\Extraction\DriftSignal;
use App\Dto\Procurement\Parsing\Primitives\SelectorChain;
use App\Dto\Procurement\Parsing\Rules\DetailRuleSetDto;
use App\Enums\Platforms\Eis\EndpointKey;
use App\Enums\Procurement\DetailSnapshotStatus;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Services\Platforms\Eis\EisDefaultParsingRules;
use App\Services\Procurement\Platform\Contracts\DocumentListExtractor;
use App\Services\Procurement\Platform\Contracts\DocumentUrlPolicy;
use App\Services\Procurement\Platform\Contracts\DriftCollector;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Разбор вкладки `documents` карточки закупки ЕИС в {@see DocumentsSnapshot}.
 * Только HTML → DTO, без записи в БД (это `DocumentIndexer`)
 * и без скачивания файла (это `DocumentDownloader`). Ссылка на файл — АБСОЛЮТНАЯ
 * (`https://zakupki.gov.ru/44fz/filestore/...`), резолвится как есть. Строка без файла-ссылки
 * (брак вёрстки/ещё не опубликован) — пропускается, без неё нет `external_id` для дедупа.
 * При отсутствии `docDescription`/описания секции в вёрстке `kind` остаётся `null`.
 */
final readonly class DocumentsParser
{
    /** @var list<string> */
    private const array GENERIC_SECTION_TITLES = [
        'прикрепленные файлы',
        'прикреплённые файлы',
        'файл',
        'файлы',
        'документы',
    ];

    public function __construct(
        private DocumentUrlPolicy $targetValidator,
        private EisPolicy $policy,
        private ?DetailRuleSetDto $rules = null,
        private ?DocumentListExtractor $extractor = null,
        private ?DriftCollector $drift = null,
    ) {}

    public function parse(string|Crawler $html, bool $strict = false): DocumentsSnapshot
    {
        try {
            $rules = $this->rules ?? EisDefaultParsingRules::detail();
            $docRule = $rules->documents;
            $crawler = $html instanceof Crawler ? $html : new Crawler($html);
            $block = CardDomHelper::firstMatching($crawler, $docRule?->containerSelectors, 'div.blockFilesTabDocs');

            if ($block->count() === 0) {
                $fallbackSelector = $docRule?->containerSelectors?->selectors[0]->selector ?? 'div.blockFilesTabDocs';
                $this->drift?->record(new DriftSignal('documents_container_missing', StageCode::Detail, $fallbackSelector));
                CardDomHelper::logWarning('Вкладка documents не содержит контейнер вложений; snapshot неполный', [
                    'filestore_links' => $crawler->filter('a[href*="filestore"]')->count(),
                ]);

                return $this->snapshot(status: DetailSnapshotStatus::Incomplete);
            }

            $documents = [];
            $incomplete = false;

            if ($this->extractor !== null && $docRule !== null && $docRule->itemSelectors !== null) {
                $ownerDocument = $crawler->getNode(0)?->ownerDocument;
                if (! $ownerDocument instanceof \DOMDocument) {
                    $ownerDocument = new \DOMDocument;
                    $rawHtml = is_string($html) ? $html : $crawler->html();
                    @$ownerDocument->loadHTML('<?xml encoding="UTF-8">'.$rawHtml, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET | LIBXML_COMPACT);
                }
                $extracted = $this->extractor->extract(new \DOMXPath($ownerDocument), $docRule);
                $expectedItemsCount = 0;
                foreach (CardDomHelper::firstMatching($block, $docRule->itemSelectors, 'div.attachment') as $row) {
                    // Extra links in one row cannot compensate for an empty sibling row.
                    $links = CardDomHelper::firstMatching(new Crawler($row), $docRule->urlSelectors, 'span.section__value > a');
                    $expectedItemsCount += max(1, $links->count());
                }
                if (count($extracted) < $expectedItemsCount) {
                    $incomplete = true;
                }

                $titleMap = $this->indexLinkTitles($block);
                $kindMap = $this->indexLinkKinds($block, $docRule->itemSelectors);
                foreach ($extracted as $item) {
                    $href = $item['url'];
                    $externalId = $this->externalIdFromHref($href);
                    if ($externalId === null || $href === null) {
                        $incomplete = true;

                        continue;
                    }

                    $attrTitle = $titleMap[$href] ?? $titleMap[$this->absoluteUrl($href)] ?? null;
                    $title = $attrTitle !== null && trim($attrTitle) !== ''
                        ? trim($attrTitle)
                        : ($item['title'] !== null && trim($item['title']) !== '' ? trim($item['title']) : '');
                    $kind = $kindMap[$href] ?? $kindMap[$this->absoluteUrl($href)] ?? $this->extractSectionKind($block);
                    $sourceUrl = $this->absoluteUrl($href);
                    $this->targetValidator->assertDocumentUrl(url: $sourceUrl);

                    $documents[$externalId] ??= new DocumentData(
                        title: $title,
                        kind: $kind,
                        sourceUrl: $sourceUrl,
                        externalId: $externalId,
                    );
                }
            } else {
                $rows = CardDomHelper::firstMatching($block, $docRule?->itemSelectors, 'div.attachment');
                $rows->each(function (Crawler $row) use (&$documents, &$incomplete, $docRule, $block): void {
                    $links = CardDomHelper::firstMatching($row, $docRule?->urlSelectors, 'span.section__value > a');
                    if ($links->count() === 0) {
                        $incomplete = true;
                    }
                    foreach ($links as $node) {
                        $document = $this->parseLink($row, new Crawler($node), $links->count() === 1 ? $docRule?->titleSelectors : null, $block);
                        if ($document === null) {
                            $incomplete = true;

                            continue;
                        }

                        $documents[$document->externalId ?? throw new \LogicException('Missing parsed document uid.')] ??= $document;
                    }
                });
            }

            if ($this->hasSuppressedFilestoreLinks(container: $block, recognized: array_keys($documents))) {
                $incomplete = true;
            }

            return $this->snapshot(
                status: $incomplete ? DetailSnapshotStatus::Incomplete : DetailSnapshotStatus::Complete,
                documents: array_values($documents),
            );
        } catch (\Throwable $exception) {
            if ($strict) {
                throw $exception;
            }
            CardDomHelper::logWarning('Разбор вкладки documents провалился целиком; snapshot failed', [
                'exception' => $exception->getMessage(),
            ]);

            return $this->snapshot(status: DetailSnapshotStatus::Failed);
        }
    }

    /** @return array<string, ?string> */
    private function indexLinkTitles(Crawler $block): array
    {
        $map = [];
        foreach ($block->filter('a[href]') as $node) {
            $link = new Crawler($node);
            $linkHref = $link->attr('href');
            if (! is_string($linkHref) || $linkHref === '') {
                continue;
            }
            $title = $link->attr('title');
            $map[$linkHref] ??= $title;
            $abs = $this->absoluteUrl($linkHref);
            $map[$abs] ??= $title;
        }

        return $map;
    }

    /** @return array<string, ?string> */
    private function indexLinkKinds(Crawler $block, ?SelectorChain $itemSelectors = null): array
    {
        $map = [];
        $rows = CardDomHelper::firstMatching($block, $itemSelectors, 'div.attachment');
        $rows->each(function (Crawler $row) use (&$map, $block): void {
            $kind = $this->extractRowKind($row) ?? $this->extractSectionKind($row, $block);
            if ($kind === null) {
                return;
            }
            foreach ($row->filter('a[href]') as $node) {
                $linkHref = (new Crawler($node))->attr('href');
                if (! is_string($linkHref) || $linkHref === '') {
                    continue;
                }
                $map[$linkHref] ??= $kind;
                $map[$this->absoluteUrl($linkHref)] ??= $kind;
            }
        });

        return $map;
    }

    private function parseLink(Crawler $row, Crawler $link, ?SelectorChain $titleSelectors, Crawler $block): ?DocumentData
    {
        $href = $link->attr('href');
        $externalId = $this->externalIdFromHref($href);

        if ($externalId === null || $href === null) {
            CardDomHelper::logWarning('Строка вкладки documents без распознаваемого uid пропущена', ['href' => $href]);

            return null;
        }

        $title = $link->attr('title');
        if ($title === null || trim($title) === '') {
            $titleNode = $titleSelectors !== null ? CardDomHelper::firstMatching($row, $titleSelectors, 'span.section__value > a') : $link;
            $title = $titleNode->count() > 0 ? trim($titleNode->text()) : trim($link->text());
        } else {
            $title = trim($title);
        }

        $kind = $this->extractRowKind($row) ?? $this->extractSectionKind($row, $block);

        $sourceUrl = $this->absoluteUrl($href);
        $this->targetValidator->assertDocumentUrl(url: $sourceUrl);

        return new DocumentData(
            title: $title,
            kind: $kind,
            sourceUrl: $sourceUrl,
            externalId: $externalId,
        );
    }

    private function extractRowKind(Crawler $row): ?string
    {
        foreach (['data-doc-description', 'data-kind'] as $attr) {
            $value = $this->normalizeKind($row->attr($attr));
            if ($value !== null) {
                return $value;
            }
        }

        foreach (['.docDescription', '.doc-description', 'span.section__title', 'div.section__title'] as $selector) {
            $nodes = $row->filter($selector);
            if ($nodes->count() === 0) {
                continue;
            }
            $value = $this->normalizeKind($nodes->first()->text());
            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }

    private function extractSectionKind(Crawler $row, ?Crawler $fallbackBlock = null): ?string
    {
        $section = $row->closest('.notice-documents');
        if ($section === null && $fallbackBlock !== null) {
            $section = $fallbackBlock->closest('.notice-documents');
        }
        if ($section === null || $section->count() === 0) {
            return null;
        }

        foreach ($section->filter('.col-sm-6.b-r .section__title, .col-sm-6 .section__title, .blockInfo__title') as $node) {
            $crawler = new Crawler($node);
            if ($crawler->closest('.blockFilesTabDocs') !== null) {
                continue;
            }
            $value = $this->normalizeKind($crawler->text());
            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }

    private function normalizeKind(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $normalized = CardDomHelper::normalizeWhitespace($raw);
        if ($normalized === '') {
            return null;
        }
        if (in_array(mb_strtolower($normalized), self::GENERIC_SECTION_TITLES, true)) {
            return null;
        }

        return $normalized;
    }

    /**
     * Тихий отказ: страница несёт ссылки `filestore`, а
     * распознано 0 документов — признак разошедшейся вёрстки, обязан быть виден в логе.
     */
    /** @param list<array-key> $recognized */
    private function hasSuppressedFilestoreLinks(Crawler $container, array $recognized): bool
    {
        $uids = [];
        $unidentified = 0;
        foreach ($container->filter('a[href*="filestore"]') as $link) {
            $uid = $this->externalIdFromHref((new Crawler($link))->attr('href'));
            if ($uid === null) {
                $unidentified++;
            } else {
                $uids[$uid] = true;
            }
        }
        $incomplete = $unidentified > 0 || array_diff(array_keys($uids), $recognized) !== [];
        if ($incomplete) {
            CardDomHelper::logWarning('На вкладке documents есть нераспознанные ссылки filestore; snapshot неполный', [
                'filestore_uids' => count($uids),
                'unidentified' => $unidentified,
                'recognized' => count($recognized),
            ]);
        }

        return $incomplete;
    }

    /** @param list<DocumentData> $documents */
    private function snapshot(DetailSnapshotStatus $status, array $documents = []): DocumentsSnapshot
    {
        return new DocumentsSnapshot(status: $status, documents: $documents);
    }

    private function externalIdFromHref(?string $href): ?string
    {
        return EisDocumentIdExtractor::fromUrl($href);
    }

    private function absoluteUrl(string $href): string
    {
        if (str_starts_with($href, '//')) {
            return 'https:'.$href;
        }

        if (str_starts_with($href, 'http://') || str_starts_with($href, 'https://')) {
            return $href;
        }

        $base = (new SafeUrl($this->policy->endpoints->get(EndpointKey::Card->value)->url))->origin->value();

        return $base.'/'.ltrim($href, '/');
    }
}
