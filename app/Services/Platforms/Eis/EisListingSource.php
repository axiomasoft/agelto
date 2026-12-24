<?php

declare(strict_types=1);

namespace App\Services\Platforms\Eis;

use App\Dto\Platforms\Eis\EisListingCursor;
use App\Dto\Platforms\Eis\EisListingFilter;
use App\Dto\Platforms\Eis\EisListingProbeFilter;
use App\Dto\Platforms\Eis\EisPolicy;
use App\Dto\Procurement\Acquisition\Fetch\FetchBlocked;
use App\Dto\Procurement\Acquisition\Fetch\FetchDeferred;
use App\Dto\Procurement\Acquisition\Fetch\ProcurementSummaries;
use App\Dto\Procurement\Acquisition\Listing\ListingFetched;
use App\Dto\Procurement\Acquisition\Listing\ListingFetchResult;
use App\Dto\Procurement\Acquisition\Listing\ListingPage;
use App\Dto\Procurement\Acquisition\Listing\ListingRequest;
use App\Dto\Procurement\Network\Control\OutboundExecutionContext;
use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Network\Http\DecodedTextBody;
use App\Dto\Procurement\Network\Http\HttpRequestPayload;
use App\Dto\Procurement\Network\Http\ResponseEnvelope;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Network\Outcome\TransportBlocked;
use App\Dto\Procurement\Network\Outcome\TransportDeferred;
use App\Dto\Procurement\Network\Outcome\TransportSucceeded;
use App\Dto\Procurement\Parsing\Rules\ListingRuleSetDto;
use App\Dto\Procurement\Platform\Diagnostics\ExpectedResource;
use App\Dto\Procurement\Platform\Diagnostics\ResponseAssessment;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Platforms\Eis\EisXmlParseFailure;
use App\Enums\Platforms\Eis\EndpointKey;
use App\Enums\Platforms\Eis\ListingSourceMode;
use App\Enums\Procurement\BrowseHub\ExpectedFormat;
use App\Enums\Procurement\Document\DesktopTaskError;
use App\Enums\Procurement\Errors\FailureNode;
use App\Enums\Procurement\Errors\FailureRecovery;
use App\Enums\Procurement\Network\IdempotencyClass;
use App\Enums\Procurement\Network\NetworkDeferralReason;
use App\Enums\Procurement\Network\TrafficClass;
use App\Enums\Procurement\Platform\AssessmentReason;
use App\Enums\Procurement\Platform\Completeness;
use App\Enums\Procurement\Platform\FailureScope;
use App\Enums\Procurement\Platform\SourceTransport;
use App\Enums\Procurement\Platform\TerminalProof;
use App\Enums\Procurement\Process\Core\AcquisitionKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Exceptions\Procurement\Crawler\OutboundRequestDeadlineExceeded;
use App\Exceptions\Procurement\Crawler\SourceResponseLimitExceeded;
use App\Services\Platforms\Eis\Card\CardDomHelper;
use App\Services\Platforms\Eis\Csv\EisCsvParser;
use App\Services\Platforms\Eis\Csv\EisSummaryParser;
use App\Services\Platforms\Eis\Listing\EisRssListingParser;
use App\Services\Procurement\Platform\Contracts\DesktopListingTransport;
use App\Services\Procurement\Platform\Contracts\ListingSource;
use App\Services\Procurement\Platform\Contracts\PlatformOutbound;
use App\Services\Procurement\Platform\Contracts\ResponseValidator;
use App\Services\Procurement\Platform\Contracts\TabularReader;
use App\Services\Procurement\Platform\Contracts\TabularSummaryMapper;
use Illuminate\Support\Str;

final readonly class EisListingSource implements ListingSource, ResponseValidator
{
    public function __construct(
        private EisPolicy $policy,
        private PlatformOutbound $outbound,
        private ProcessUuid $targetId,
        private ?ListingRuleSetDto $rules = null,
        private ?TabularReader $csvReader = null,
        private ?TabularSummaryMapper $summaryMapper = null,
        private ?DesktopListingTransport $desktopTransport = null,
    ) {}

    public function assess(ResponseEnvelope $response, ExpectedResource $expected): ResponseAssessment
    {
        if (! $expected->request instanceof ListingRequest) {
            throw new \InvalidArgumentException('Listing validator requires a listing request.');
        }

        return $this->parse($expected->request, $response)->assessment;
    }

    public function plan(ListingRequest $request): OutboundRequestPlan
    {
        $cursor = $this->cursor($request);
        $filter = $request->filter;
        if (! $filter instanceof EisListingFilter && ! $filter instanceof EisListingProbeFilter) {
            throw new \InvalidArgumentException('Expected EIS filter.');
        }
        $rules = $this->rules ?? EisDefaultParsingRules::listing();
        $pageParam = $rules->transport->pageParam ?? 'from';
        $pageSizeParam = $rules->transport->pageSizeParam ?? 'to';
        $day = (new \DateTimeImmutable($cursor->day))->format('d.m.Y');
        $query = [...$filter->query(),
            $pageParam => (string) $cursor->firstRow, $pageSizeParam => (string) ($cursor->firstRow + $this->policy->blockSize - 1),
            'fz44' => EisDefaultParsingRules::LISTING_QUERY_FLAGS['fz44'],
            'sortBy' => $filter->sortBy,
            'sortDirection' => $filter instanceof EisListingFilter
                ? ($filter->sortAscending ? 'true' : 'false')
                : EisDefaultParsingRules::LISTING_QUERY_FLAGS['sortDirection'],
            $cursor->dateField.'DateFrom' => $day, $cursor->dateField.'DateTo' => $day,
            'priceFromGeneral' => EisListingCursor::decimal($cursor->lowCents),
            ...($cursor->highCents !== null
                ? ['priceToGeneral' => EisListingCursor::decimal($cursor->highCents)]
                : []),
            ...array_diff_key(EisDefaultParsingRules::LISTING_QUERY_FLAGS, ['fz44' => true, 'sortDirection' => true]),
        ];
        $endpoint = $this->policy->endpoints->get(EndpointKey::Listing->value);
        $isRss = $this->policy->listingSourceMode === ListingSourceMode::Rss->value;
        $targetUrl = $isRss
            ? 'https://zakupki.gov.ru/epz/order/extendedsearch/rss'
            : $endpoint->url;
        if ($isRss) {
            $query = array_filter(
                $query,
                static fn (string $key): bool => ! str_ends_with($key, 'Csv'),
                ARRAY_FILTER_USE_KEY,
            );
        }
        $profile = $isRss ? $endpoint->profile->withCharsetDefault('UTF-8') : $endpoint->profile;

        return new OutboundRequestPlan(new ProcessUuid((string) Str::uuid()), $this->targetId, $rules->transport->method,
            new SafeUrl($targetUrl.'?'.http_build_query($query)), $profile,
            $request->kind === AcquisitionKind::Archive ? TrafficClass::ArchiveListing : TrafficClass::FreshListing, IdempotencyClass::ReadOnly);
    }

    public function fetch(ListingRequest $request, ExecutionContext|OutboundExecutionContext $context): ListingFetchResult
    {
        if ($request->filter instanceof EisListingProbeFilter && ! $context instanceof OutboundExecutionContext) {
            throw new \InvalidArgumentException('Unfiltered listing comparison requires a diagnostic operation.');
        }
        $plan = $this->plan($request);
        $useDesktop = $this->policy->listingTransport === SourceTransport::DesktopBrowser->value
            && $context instanceof ExecutionContext
            && $this->desktopTransport !== null;

        if ($useDesktop) {
            $cursor = $this->cursor($request);
            $isRss = $this->policy->listingSourceMode === ListingSourceMode::Rss->value;
            $format = $isRss ? ExpectedFormat::Rss->value : ExpectedFormat::Csv->value;
            $ext = $isRss ? 'xml' : 'csv';
            $readingKey = hash('sha256', json_encode([
                'v' => 1,
                'stage' => StageCode::Listing->value,
                'kind' => $request->kind->value,
                'format' => $format,
                'cursor' => $request->cursor->payloadHash->hex,
                'url' => $plan->url->reveal(),
            ], JSON_THROW_ON_ERROR));
            $outcome = $this->desktopTransport->fetch(
                plan: $plan,
                context: $context,
                platformCode: EisDefinition::CODE,
                routeProfileKey: $this->policy->listingDesktopRouteProfile,
                refererUrl: 'https://zakupki.gov.ru/',
                expectedFilename: sprintf('eis-listing-%s-r%d.%s', $cursor->day, $cursor->firstRow, $ext),
                allowDirect: $this->policy->listingDesktopAllowDirect,
                pollDeferSeconds: $this->policy->listingDesktopPollDeferSeconds,
                maxAttempts: $this->policy->listingDesktopMaxAttempts,
                expectedFormat: $format,
                readingKey: $readingKey,
                readingContext: [
                    'stage' => StageCode::Listing->value,
                    'format' => $format,
                    'day' => $cursor->day,
                    'first_row' => $cursor->firstRow,
                    'kind' => $request->kind->value,
                ],
            );
        } else {
            $payload = new HttpRequestPayload(headers: [
                'user-agent' => config()->string('outbound.http.user_agent'),
                'referer' => 'https://zakupki.gov.ru/',
            ]);
            $outcome = $this->outbound->execute($plan, $context, $payload);
        }

        if ($outcome instanceof TransportDeferred) {
            return new FetchDeferred($outcome->reason, $outcome->retryAt);
        }
        if ($outcome instanceof TransportBlocked) {
            return new FetchBlocked($outcome->reason);
        }
        if (! $outcome instanceof TransportSucceeded) {
            throw new \LogicException('Unknown transport outcome.');
        }

        $response = $outcome->response;
        $body = $response->body instanceof DecodedTextBody ? $response->body->utf8 : '';
        if (EisDefaultParsingRules::isVarnishEmptyResponse($response->status, $body)) {
            if ($useDesktop && $outcome->physicalRequestId !== null) {
                $this->desktopTransport->reject(
                    $outcome->physicalRequestId,
                    DesktopTaskError::VarnishEmpty->value,
                    'EIS listing response returned 0-byte body (Varnish cold cache).',
                );
            }

            return new FetchDeferred(
                NetworkDeferralReason::DependencyUnavailable,
                new RetryAt($context->dbNow()->value->add(new \DateInterval('PT'.$this->policy->varnishEmptyRetrySeconds.'S'))),
            );
        }
        $expectedContentRegex = $this->policy->listingSourceMode === ListingSourceMode::Rss->value
            ? EisDefaultParsingRules::RSS_CONTENT_TYPE_REGEX
            : EisDefaultParsingRules::LISTING_CONTENT_TYPE_REGEX;
        $isCsvContent = preg_match($expectedContentRegex, $response->header('content-type') ?? '') === 1;
        $isWaf = in_array($response->status, EisDefaultParsingRules::WAF_HTTP_STATUSES, true)
            || EisDefaultParsingRules::isAnubisHtml($body);
        if ($isWaf || in_array($response->status, EisDefaultParsingRules::TRANSIENT_HTTP_STATUSES, true)
            || (! $isCsvContent && EisDefaultParsingRules::isTransientErrorHtml($body))) {
            if ($useDesktop && $outcome->physicalRequestId !== null) {
                $this->desktopTransport->reject(
                    $outcome->physicalRequestId,
                    $isWaf ? DesktopTaskError::AntibotOrHtmlPayload->value : DesktopTaskError::UpstreamErrorPage->value,
                    'EIS listing response rejected as WAF or transient HTML.',
                );
            }
            $reason = $isWaf ? NetworkDeferralReason::RateLimit : NetworkDeferralReason::DependencyUnavailable;

            return new FetchDeferred(
                $reason,
                new RetryAt($context->dbNow()->value->add(new \DateInterval('PT'.EisDefaultParsingRules::WAF_RETRY_DELAY_SECONDS.'S'))),
            );
        }

        $page = $this->parse($request, $response, $context);
        if (
            $useDesktop
            && $outcome->physicalRequestId !== null
            && ! $page->assessment->usable()
            && ! in_array($page->assessment->reason, [AssessmentReason::Overflow, AssessmentReason::RepeatedPage], true)
        ) {
            $this->desktopTransport->reject(
                $outcome->physicalRequestId,
                'invalid_listing_'.$page->assessment->reason->value,
                'Uploaded listing failed EIS assessment: '.$page->assessment->reason->value,
            );
        }

        return new ListingFetched($page, $useDesktop ? $outcome->physicalRequestId : null);
    }

    public function parse(ListingRequest $request, ResponseEnvelope $response, ExecutionContext|OutboundExecutionContext|null $context = null): ListingPage
    {
        $cursor = $this->cursor($request);
        $body = $response->body instanceof DecodedTextBody ? $response->body->utf8 : '';
        $filter = $request->filter;
        if (! $filter instanceof EisListingFilter && ! $filter instanceof EisListingProbeFilter) {
            throw new \InvalidArgumentException('Expected EIS filter.');
        }
        $hash = ContentHash::of($body);
        $invalid = static fn (AssessmentReason $reason, int $rows = 0, ?FailureScope $failureScope = null): ListingPage => new ListingPage(
            new ProcurementSummaries([]), $rows, new ResponseAssessment(Completeness::Partial, $reason, $hash, failureScope: $failureScope), TerminalProof::None, null);
        $rules = $this->rules ?? EisDefaultParsingRules::listing();
        if ($this->policy->listingSourceMode === ListingSourceMode::Rss->value) {
            if ($response->status !== 200 || $body === ''
                || preg_match(EisDefaultParsingRules::RSS_CONTENT_TYPE_REGEX, $response->header('content-type') ?? '') !== 1) {
                return $invalid(AssessmentReason::InvalidResponse);
            }
            if (strlen($body) > $this->policy->endpoints->get(EndpointKey::Listing->value)->profile->maxTextBytes) {
                return $invalid(AssessmentReason::Overflow);
            }
            $rssResult = (new EisRssListingParser)->parseDetailed($body);
            if ($rssResult instanceof EisXmlParseFailure) {
                $isUnexpectedSchema = $rssResult->recovery() === FailureRecovery::Escalate;
                if ($isUnexpectedSchema) {
                    CardDomHelper::logWarning('RSS-лента ЕИС не соответствует ожидаемой схеме', [
                        'reason' => FailureNode::code($rssResult),
                        'recovery' => $rssResult->recovery()->value,
                        'alert_signal' => 'eis_xml_unexpected_schema',
                    ]);
                }

                return $invalid(
                    $rssResult->assessmentReason(),
                    0,
                    $isUnexpectedSchema ? FailureScope::Adapter : FailureScope::Origin,
                );
            }
            if ($rssResult->hasDefects()) {
                return $invalid(
                    AssessmentReason::SchemaMismatch,
                    $rssResult->rawCount,
                    $rssResult->acceptedCount === 0 ? FailureScope::Adapter : FailureScope::Item,
                );
            }
            $timezone = $rules->dateParsing->timezone !== ''
                ? new \DateTimeZone($rules->dateParsing->timezone)
                : $this->policy->sourceTimezone;
            $expectedDay = $cursor->day;
            foreach ($rssResult->summaries->items as $summary) {
                $context?->tick();
                $dateForAxis = $cursor->dateField === 'publish' ? $summary->publishedAt : $summary->updatedAt;
                $summaryDay = $dateForAxis->setTimezone($timezone)->format('Y-m-d');
                $priceMatches = $summary->initialPrice === null
                    || $this->priceWithinCursorBounds($summary->initialPrice, $cursor->lowCents, $cursor->highCents);
                if ($summaryDay !== $expectedDay || ! $priceMatches || ! $filter->acceptsStage($summary->sourceStage)) {
                    return $invalid(AssessmentReason::FilterMismatch, $rssResult->rawCount);
                }
            }
            $rssCount = $rssResult->acceptedCount;
            if ($rssCount >= $this->policy->blockSize) {
                return new ListingPage(
                    $rssResult->summaries,
                    $rssCount,
                    new ResponseAssessment(Completeness::Partial, AssessmentReason::Overflow, $hash),
                    TerminalProof::None,
                    null,
                    canVerifyCoverage: false,
                );
            }

            return new ListingPage(
                $rssResult->summaries,
                $rssCount,
                new ResponseAssessment(
                    $rssCount === 0 ? Completeness::CompleteEmpty : Completeness::Complete,
                    $rssCount === 0 ? AssessmentReason::Empty : AssessmentReason::Valid,
                    $hash,
                ),
                $rssCount === 0 ? TerminalProof::SemanticEmpty : TerminalProof::ShortPage,
                null,
                canVerifyCoverage: false,
            );
        }
        if ($response->status !== 200 || ! preg_match(EisDefaultParsingRules::LISTING_CONTENT_TYPE_REGEX, $response->header('content-type') ?? '') || $body === '') {
            return $invalid(AssessmentReason::InvalidResponse);
        }
        if (strlen($body) > $this->policy->endpoints->get(EndpointKey::Listing->value)->profile->maxTextBytes) {
            return $invalid(AssessmentReason::Overflow);
        }
        $count = 0;
        try {
            $context?->tick();
            $batch = (new EisCsvParser($this->csvReader, $rules->csvDialect))->parseBatch($body, microtime(true) + $this->policy->listing->parserSeconds, tick: $context === null ? null : $context->tick(...));
            $count = $batch['records'];
            if ($batch['header'] === null || ! $this->hasRequiredHeaders($rules, $batch['header'])) {
                return $invalid(AssessmentReason::SchemaMismatch, $count);
            }
            $rows = $batch['rows'];
            if ($count > $this->policy->blockSize) {
                return $invalid(AssessmentReason::Overflow, $count);
            }
            $timezone = $rules->dateParsing->timezone !== '' ? $rules->dateParsing->timezone : $this->policy->sourceTimezone->getName();
            $parser = new EisSummaryParser(new EisSourceClock($timezone), $rules, $this->summaryMapper);
            $day = (new \DateTimeImmutable($cursor->day))->format('d.m.Y');
            $dateColumn = $this->dateColumnForField($rules, $cursor->dateField, $batch['header']);
            $summaries = [];
            $malformed = $batch['malformed'];
            foreach ($rows as $row) {
                $context?->tick();
                try {
                    $summary = $parser->parse($row);
                } catch (\UnexpectedValueException|\InvalidArgumentException) {
                    // Inspect the rest of the batch to distinguish an isolated bad field
                    // from a schema failure regardless of the order of the rows.
                    $malformed++;

                    continue;
                }
                $dateValue = $row[$dateColumn] ?? '';
                $priceMatches = true;
                if ($summary->initialPrice !== null) {
                    $priceMatches = $this->priceWithinCursorBounds($summary->initialPrice, $cursor->lowCents, $cursor->highCents);
                }
                if (! str_starts_with(trim($dateValue), $day) || ! $priceMatches
                    || ! $filter->acceptsStage($summary->sourceStage)) {
                    return $invalid(AssessmentReason::FilterMismatch, $count);
                }
                $summaries[] = $summary;
            }
            if ($malformed > 0) {
                // A validated row proves the header/parser contract; isolated malformed records
                // still invalidate this whole block, without indicting the adapter version.
                return $invalid(AssessmentReason::SchemaMismatch, $count,
                    $summaries === [] ? FailureScope::Adapter : FailureScope::Item);
            }
        } catch (SourceResponseLimitExceeded|OutboundRequestDeadlineExceeded) {
            return $invalid(AssessmentReason::Overflow);
        } catch (\UnexpectedValueException|\InvalidArgumentException) {
            return $invalid(AssessmentReason::SchemaMismatch, $count);
        }
        $items = new ProcurementSummaries($summaries);
        foreach ($request->observedPages as $previous) {
            if ($count > 0 && $previous->hex === $items->digest(false)->hex) {
                return new ListingPage($items, $count, new ResponseAssessment(Completeness::Partial, AssessmentReason::RepeatedPage, $hash), TerminalProof::None, null);
            }
        }
        $terminal = $count === 0 ? TerminalProof::SemanticEmpty : ($count < $this->policy->blockSize ? TerminalProof::ShortPage : TerminalProof::None);
        if ($terminal === TerminalProof::None && $cursor->firstRow + $count > $this->policy->listing->maxBlocks * $this->policy->blockSize) {
            return new ListingPage($items, $count, new ResponseAssessment(Completeness::Partial, AssessmentReason::Overflow, $hash), TerminalProof::None, null);
        }

        return new ListingPage($items, $count,
            new ResponseAssessment($count === 0 ? Completeness::CompleteEmpty : Completeness::Complete, $count === 0 ? AssessmentReason::Empty : AssessmentReason::Valid, $hash),
            $terminal, $terminal === TerminalProof::None ? $cursor->next($this->policy->blockSize)->envelope() : null);
    }

    private function cursor(ListingRequest $request): EisListingCursor
    {
        if ($request->registry !== 'fz44' || (! $request->filter instanceof EisListingFilter && ! $request->filter instanceof EisListingProbeFilter)) {
            throw new \InvalidArgumentException('EIS registry/filter mismatch.');
        }
        $cursor = EisListingCursor::decode($request->cursor);
        if ($cursor->filterHash->hex !== $request->filter->fingerprint()->hex || $cursor->blockSize !== $this->policy->blockSize) {
            throw new \InvalidArgumentException('EIS cursor does not belong to this filter/policy.');
        }

        return $cursor;
    }

    /** @param list<string> $headers */
    private function hasRequiredHeaders(ListingRuleSetDto $rules, array $headers): bool
    {
        if ($rules->columns === null) {
            return array_diff(EisDefaultParsingRules::LISTING_REQUIRED_HEADERS, $headers) === [];
        }

        $matchedAnyRequired = false;
        foreach ($rules->columns->columns as $column) {
            if (! $column->required || $column->headerAliases === []) {
                continue;
            }
            $matchedAnyRequired = true;
            if (array_intersect($column->headerAliases, $headers) === []) {
                return false;
            }
        }

        return $matchedAnyRequired || array_diff(EisDefaultParsingRules::LISTING_REQUIRED_HEADERS, $headers) === [];
    }

    /** @param list<string> $headers */
    private function dateColumnForField(ListingRuleSetDto $rules, string $dateField, array $headers = []): string
    {
        $target = $dateField === 'publish' ? 'publishedAt' : 'updatedAt';
        if ($rules->columns !== null) {
            foreach ($rules->columns->columns as $column) {
                if ($column->targetField === $target && $column->headerAliases !== []) {
                    foreach ($column->headerAliases as $alias) {
                        if (in_array($alias, $headers, true)) {
                            return $alias;
                        }
                    }

                    return $column->headerAliases[0];
                }
            }
        }

        return $dateField === 'publish' ? 'Дата размещения' : 'Дата обновления';
    }

    private function priceWithinCursorBounds(string $initialPrice, int $lowCents, ?int $highCents): bool
    {
        $normalized = trim($initialPrice);
        if (! is_numeric($normalized) || preg_match('/^\d+(?:\.\d+)?$/D', $normalized) !== 1) {
            return false;
        }
        $cents = bcmul($normalized, '100', 6);

        return bccomp($cents, (string) $lowCents, 6) >= 0
            && ($highCents === null || bccomp($cents, (string) $highCents, 6) <= 0);
    }
}
