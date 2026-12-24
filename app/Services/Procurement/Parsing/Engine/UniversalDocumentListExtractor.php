<?php

declare(strict_types=1);

namespace App\Services\Procurement\Parsing\Engine;

use App\Dto\Procurement\Parsing\Rules\DocumentsRule;
use App\Services\Procurement\Document\DocumentExtensionDetector;
use App\Services\Procurement\Platform\Contracts\DocumentListExtractor;
use App\Services\Procurement\Platform\Contracts\DocumentUrlPolicy;
use App\Services\Procurement\Platform\Contracts\DomExtractor;
use DOMNode;
use DOMXPath;

/**
 * Универсальный экстрактор списка документов из DOM карточки закупки.
 */
final class UniversalDocumentListExtractor implements DocumentListExtractor
{
    public function __construct(
        private readonly DomExtractor $dom,
        private readonly ?DocumentUrlPolicy $urlPolicy = null,
    ) {}

    /**
     * @return list<array{
     *     title: string|null,
     *     url: string|null,
     *     hash: string|null,
     *     size: string|null,
     *     published_at: string|null,
     * }>
     */
    public function extract(DOMXPath $xpath, DocumentsRule $rule): array
    {
        if ($rule->itemSelectors === null) {
            return [];
        }

        if ($rule->containerSelectors !== null) {
            $containers = $this->dom->queryAll($xpath, $rule->containerSelectors);
            if ($containers === []) {
                return [];
            }

            $items = [];
            foreach ($containers as $container) {
                foreach ($this->dom->queryAll($xpath, $rule->itemSelectors, $container) as $node) {
                    $items[] = $node;
                }
            }
        } else {
            $items = $this->dom->queryAll($xpath, $rule->itemSelectors);
        }
        $allowedExtensions = array_map(
            static fn (string $ext): string => ltrim(mb_strtolower(trim($ext)), '.'),
            $rule->allowedExtensions,
        );

        $results = [];
        $lastPolicyFailure = null;

        foreach ($items as $itemNode) {
            foreach ($this->links($xpath, $itemNode, $rule) as [$rawUrl, $title]) {
                try {
                    $url = $this->sanitizeDocumentUrl($rawUrl);
                } catch (\InvalidArgumentException|\DomainException $failure) {
                    $lastPolicyFailure = $failure;

                    continue;
                }
                if ($url === null) {
                    continue;
                }

                if ($allowedExtensions !== [] && ! $this->matchesAllowedExtension($url, $allowedExtensions)) {
                    continue;
                }

                $hash = $rule->hashSelectors !== null ? $this->dom->firstText($xpath, $rule->hashSelectors, $itemNode) : null;
                $size = $rule->sizeSelectors !== null ? $this->dom->firstText($xpath, $rule->sizeSelectors, $itemNode) : null;
                $publishedAt = $rule->publishedAtSelectors !== null ? $this->dom->firstText($xpath, $rule->publishedAtSelectors, $itemNode) : null;

                $results[] = [
                    'title' => $title,
                    'url' => $url,
                    'hash' => $hash,
                    'size' => $size,
                    'published_at' => $publishedAt,
                ];
            }
        }

        if ($results === [] && $lastPolicyFailure !== null) {
            throw $lastPolicyFailure;
        }

        return $results;
    }

    /** @return \Generator<int, array{?string, ?string}> */
    private function links(DOMXPath $xpath, DOMNode $item, DocumentsRule $rule): \Generator
    {
        if ($rule->urlSelectors === null) {
            return;
        }

        // A row may contain several named attachments. Never copy a row-level
        // checksum or size to a sibling link, or reuse the first file's title.
        if ($rule->titleSelectors == $rule->urlSelectors && $rule->hashSelectors === null && $rule->sizeSelectors === null) {
            $nodes = $this->dom->queryAll($xpath, $rule->urlSelectors, $item);
            if (count($nodes) > 1) {
                foreach ($nodes as $node) {
                    $href = $node->attributes?->getNamedItem('href')?->nodeValue;
                    $title = preg_replace('/\s+/u', ' ', trim($node->textContent ?? ''));
                    yield [$href, $title];
                }

                return;
            }
        }

        yield [
            $this->dom->firstAttribute($xpath, $rule->urlSelectors, 'href', $item),
            $rule->titleSelectors !== null ? $this->dom->firstText($xpath, $rule->titleSelectors, $item) : null,
        ];
    }

    /**
     * @param  list<string>  $allowedExtensions
     */
    private function matchesAllowedExtension(?string $url, array $allowedExtensions): bool
    {
        if ($url === null || $url === '') {
            return false;
        }

        $ext = DocumentExtensionDetector::fromName(null, $url);

        return $ext !== null && in_array($ext, $allowedExtensions, true);
    }

    private function sanitizeDocumentUrl(?string $rawUrl): ?string
    {
        if ($rawUrl === null) {
            return null;
        }

        $url = trim($rawUrl);
        if ($url === '') {
            return null;
        }

        if (str_starts_with($url, '//')) {
            $url = 'https:'.$url;
        }

        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $url) === 1 && ! str_starts_with(strtolower($url), 'https://')) {
            return null;
        }

        if (str_starts_with(strtolower($url), 'https://') && $this->urlPolicy !== null) {
            $this->urlPolicy->assertDocumentUrl($url);
        }

        return $url;
    }
}
