<?php

declare(strict_types=1);

namespace App\Services\Platforms\Eis\Card;

use App\Dto\Procurement\Details\CommonInfoSnapshot;
use App\Dto\Procurement\Details\DocumentsSnapshot;
use App\Dto\Procurement\Details\JournalEntryData;
use App\Dto\Procurement\Details\SupplierResultsData;
use App\Dto\Procurement\Parsing\Rules\DetailRuleSetDto;
use Symfony\Component\DomCrawler\Crawler;

final readonly class EisDetailParser
{
    public function __construct(
        private CommonInfoParser $common,
        private PartiesParser $parties,
        private DocumentsParser $documentsParser,
        private EventJournalParser $journal,
        private SupplierResultsParser $results,
        private ?DetailRuleSetDto $rules = null,
    ) {}

    public function rules(): ?DetailRuleSetDto
    {
        return $this->rules;
    }

    public function commonInfo(string|Crawler $html, bool $strict = false): CommonInfoSnapshot
    {
        $crawler = $html instanceof Crawler ? $html : new Crawler($html);
        $partiesResult = $this->parties->parseWithReconciliation(html: $crawler, strict: $strict);

        return $this->common->parse(html: $crawler, strict: $strict)->withParties(
            parties: $partiesResult['parties'],
            partiesComplete: $partiesResult['complete'],
        );
    }

    public function documents(string|Crawler $html, bool $strict = false): DocumentsSnapshot
    {
        return $this->documentsParser->parse(html: $html, strict: $strict);
    }

    /** @return list<JournalEntryData> */
    public function eventJournal(string|Crawler $html, bool $strict = false): array
    {
        return $this->journal->parse(html: $html, strict: $strict);
    }

    public function supplierResults(string|Crawler $html, bool $strict = false): SupplierResultsData
    {
        return $this->results->parse(html: $html, strict: $strict);
    }
}
