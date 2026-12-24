<?php

declare(strict_types=1);

namespace App\Services\Platforms\Eis;

use App\Dto\Platforms\Eis\EisCardRoutes;
use App\Dto\Platforms\Eis\EisPolicy;
use App\Dto\Procurement\Acquisition\Detail\DetailFetched;
use App\Dto\Procurement\Acquisition\Detail\DetailFetchResult;
use App\Dto\Procurement\Acquisition\Detail\DetailRequest;
use App\Dto\Procurement\Acquisition\Detail\ProcurementSnapshot;
use App\Dto\Procurement\Acquisition\Detail\SnapshotPart;
use App\Dto\Procurement\Acquisition\Fetch\FetchBlocked;
use App\Dto\Procurement\Acquisition\Fetch\FetchDeferred;
use App\Dto\Procurement\Acquisition\Fetch\FetchItemRejected;
use App\Dto\Procurement\Details\BidData;
use App\Dto\Procurement\Details\CommonInfoData;
use App\Dto\Procurement\Details\JournalEntryData;
use App\Dto\Procurement\Details\PartyData;
use App\Dto\Procurement\Details\SupplierResultsData;
use App\Dto\Procurement\Document\Download\DocumentReference;
use App\Dto\Procurement\Document\Download\SourceDocumentKey;
use App\Dto\Procurement\Network\Control\OutboundExecutionContext;
use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Network\Http\DecodedTextBody;
use App\Dto\Procurement\Network\Http\HttpRequestPayload;
use App\Dto\Procurement\Network\Http\ResponseEnvelope;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Network\Outcome\TransportBlocked;
use App\Dto\Procurement\Network\Outcome\TransportDeferred;
use App\Dto\Procurement\Network\Outcome\TransportSucceeded;
use App\Dto\Procurement\Parsing\Rules\DetailRuleSetDto;
use App\Dto\Procurement\Platform\Diagnostics\ResponseAssessment;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Organization\ProcurementPartyRole;
use App\Enums\Platforms\Eis\DetailSourceMode;
use App\Enums\Platforms\Eis\EndpointKey;
use App\Enums\Procurement\BrowseHub\ExpectedFormat;
use App\Enums\Procurement\BrowseHub\TaskKind;
use App\Enums\Procurement\Document\DesktopTaskError;
use App\Enums\Procurement\Errors\FailureNode;
use App\Enums\Procurement\Errors\FailureRecovery;
use App\Enums\Procurement\Network\IdempotencyClass;
use App\Enums\Procurement\Network\NetworkDeferralReason;
use App\Enums\Procurement\Network\TrafficClass;
use App\Enums\Procurement\Platform\AssessmentReason;
use App\Enums\Procurement\Platform\CardTab;
use App\Enums\Procurement\Platform\Completeness;
use App\Enums\Procurement\Platform\FailureScope;
use App\Enums\Procurement\Platform\SourceTransport;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\ItemFailureReason;
use App\Enums\Procurement\ProtocolType;
use App\Services\Platforms\Eis\Card\CardDomHelper;
use App\Services\Platforms\Eis\Card\EisDetailParser;
use App\Services\Platforms\Eis\Card\EisXmlNoticeParser;
use App\Services\Procurement\Platform\Contracts\DesktopListingTransport;
use App\Services\Procurement\Platform\Contracts\DetailPartsSource;
use App\Services\Procurement\Platform\Contracts\PlatformOutbound;
use App\Services\Procurement\Platform\Contracts\StatusSource;
use Illuminate\Support\Str;
use Symfony\Component\DomCrawler\Crawler;

final readonly class EisDetailSource implements DetailPartsSource, StatusSource
{
    public function __construct(
        private EisPolicy $policy,
        private EisCardRoutes $routes,
        private EisDetailParser $parser,
        private PlatformOutbound $outbound,
        private ProcessUuid $targetId,
        private ?DetailRuleSetDto $rules = null,
        private ?DesktopListingTransport $desktopTransport = null,
    ) {}

    public function refresh(DetailRequest $request, ExecutionContext|OutboundExecutionContext $context): DetailFetchResult
    {
        return $this->fetchPart(new DetailRequest($request->registry, $request->identity, $request->locator, statusOnly: true), CardTab::CommonInfo->value, $context);
    }

    /** @return array<string,OutboundRequestPlan|null> */
    public function plans(DetailRequest $request): array
    {
        $plans = $this->planTabs($request);
        if ($plans instanceof FetchItemRejected) {
            throw new \InvalidArgumentException('Unmapped EIS detail procedure.');
        }

        return $plans;
    }

    /** @return array<string,OutboundRequestPlan|null>|FetchItemRejected */
    private function planTabs(DetailRequest $request): array|FetchItemRejected
    {
        $locator = $request->locator;
        if ($request->registry !== 'fz44' || $request->identity->platform->value !== EisDefinition::CODE
            || $request->identity->type->value !== EisDefinition::REGISTRY_44 || $locator?->schemaVersion !== 1
            || ! in_array($locator->codecId, ['eis.card', 'eis.procedure'], true)) {
            throw new \InvalidArgumentException('EIS detail identity/locator mismatch.');
        }
        $procedure = match ($locator->codecId) {
            'eis.card' => $locator->serializedPayload,
            default => $this->routes->procedureTypes[$locator->serializedPayload] ?? null,
        };
        if ($procedure === null || ! isset($this->routes->procedures[$procedure])) {
            $evidence = json_encode(['identity' => $request->identity->toArray(), 'locator_sha256' => $locator->payloadHash->hex,
                'reason' => 'unmapped_procedure'], JSON_THROW_ON_ERROR);

            return new FetchItemRejected(reason: ItemFailureReason::InvalidInput,
                assessment: new ResponseAssessment(Completeness::Unavailable, AssessmentReason::SchemaMismatch,
                    ContentHash::of($evidence), failureScope: FailureScope::Item), inputEvidence: $evidence);
        }
        $endpoint = $this->policy->endpoints->get(EndpointKey::Card->value);
        $plans = [];
        foreach ($this->routes->procedures[$procedure] as $tab => $url) {
            if ($url === null) {
                $plans[$tab] = null;

                continue;
            }
            $safe = new SafeUrl(str_replace('{regNumber}', rawurlencode($request->identity->value->value), $url));
            if (! $safe->origin->equals((new SafeUrl($endpoint->url))->origin)) {
                throw new \InvalidArgumentException('EIS card route origin mismatch.');
            }
            $plans[$tab] = new OutboundRequestPlan(new ProcessUuid((string) Str::uuid()), $this->targetId, 'GET',
                $safe, $endpoint->profile, $request->statusOnly ? TrafficClass::StatusRefresh : TrafficClass::Detail, IdempotencyClass::ReadOnly);
        }

        return $plans;
    }

    public function fetch(DetailRequest $request, ExecutionContext|OutboundExecutionContext $context): DetailFetchResult
    {
        $plans = $this->planTabs($request);
        if ($plans instanceof FetchItemRejected) {
            return $plans;
        }

        $responses = [];
        $desktopTaskIds = [];
        foreach ($plans as $tab => $plan) {
            if ($plan === null) {
                continue;
            }
            $desktopTaskId = null;
            $response = $this->executePlan($plan, $tab, $request, $context, $desktopTaskId);
            if (! $response instanceof ResponseEnvelope) {
                return $response;
            }
            $responses[$tab] = $response;
            if ($desktopTaskId !== null) {
                $desktopTaskIds[] = $desktopTaskId;
            }
        }

        $outcome = $this->parse($request, $responses);
        $this->settleDesktopTasks($desktopTaskIds, $outcome);

        return $outcome;
    }

    public function parts(DetailRequest $request): array
    {
        return [CardTab::CommonInfo->value, CardTab::Documents->value, CardTab::EventJournal->value, CardTab::SupplierResults->value];
    }

    public function fetchPart(DetailRequest $request, string $part, ExecutionContext|OutboundExecutionContext $context): DetailFetchResult
    {
        $plans = $this->planTabs($request);
        if ($plans instanceof FetchItemRejected) {
            return $plans;
        }
        if (! array_key_exists($part, $plans)) {
            throw new \InvalidArgumentException('Unknown EIS part.');
        }
        if (in_array($part, [CardTab::CommonInfo->value, CardTab::Documents->value], true)
            && in_array($this->policy->detailSourceMode, [DetailSourceMode::Xml->value, DetailSourceMode::XmlWithHtmlFallback->value], true)) {
            $resumeHtmlFallback = $this->policy->detailSourceMode === DetailSourceMode::XmlWithHtmlFallback->value
                && $this->policy->detailTransport === SourceTransport::DesktopBrowser->value
                && $context instanceof ExecutionContext
                && $this->desktopTransport !== null
                && $plans[$part] !== null
                && $this->desktopTransport->hasActiveTaskForUrl($context, TaskKind::DetailPart->value, $plans[$part]->url->reveal());

            if (! $resumeHtmlFallback) {
                $xmlOutcome = $this->tryFetchPartFromXml($request, $part, $context);
                if ($xmlOutcome !== null) {
                    return $xmlOutcome;
                }
            }
        }

        $responses = [];
        $desktopTaskId = null;
        if ($plans[$part] !== null) {
            $response = $this->executePlan($plans[$part], $part, $request, $context, $desktopTaskId);
            if (! $response instanceof ResponseEnvelope) {
                return $response;
            }
            $responses[$part] = $response;
        }
        $outcome = $this->parseTabs($request, $responses, [$part => $plans[$part]]);
        if ($outcome instanceof FetchItemRejected) {
            $this->settleDesktopTasks($desktopTaskId !== null ? [$desktopTaskId] : [], $outcome);

            return $outcome;
        }
        if (! $outcome instanceof DetailFetched) {
            return $outcome;
        }
        $s = $outcome->snapshot;
        $names = match ($part) {
            CardTab::CommonInfo->value => ['attributes', 'parties'], CardTab::Documents->value => ['documents'],
            CardTab::EventJournal->value => ['events'], CardTab::SupplierResults->value => ['results'],
            default => throw new \InvalidArgumentException('Unknown EIS part.'),
        };

        return new DetailFetched(new ProcurementSnapshot($s->identity, $s->title, $s->sourceStage,
            $s->parties, $s->items, $s->financing, $s->documents,
            array_values(array_filter($s->parts, static fn (SnapshotPart $p): bool => in_array($p->name, $names, true))),
            $s->extension, $s->sourceRevision, $s->events, $s->results, initialPrice: $s->initialPrice, regionCode: $s->regionCode, lots: $s->lots), desktopTaskId: $desktopTaskId);
    }

    private function executePlan(
        OutboundRequestPlan $plan,
        string $tab,
        DetailRequest $request,
        ExecutionContext|OutboundExecutionContext $context,
        ?ProcessUuid &$desktopTaskId = null,
    ): ResponseEnvelope|FetchDeferred|FetchBlocked {
        $context->tick();
        $useDesktop = $this->policy->detailTransport === SourceTransport::DesktopBrowser->value
            && $context instanceof ExecutionContext
            && $this->desktopTransport !== null;

        if ($useDesktop) {
            $isXml = $tab === 'view-xml';
            $ext = $isXml ? ExpectedFormat::Xml->value : ExpectedFormat::Html->value;
            $stage = $request->statusOnly ? StageCode::StatusRefresh->value : StageCode::Detail->value;
            $readingKey = hash('sha256', json_encode([
                'v' => 1,
                'stage' => $stage,
                'identity' => $request->identity->toArray(),
                'part' => $tab,
                'representation' => $ext,
                'url' => $plan->url->reveal(),
            ], JSON_THROW_ON_ERROR));
            $outcome = $this->desktopTransport->fetch(
                plan: $plan,
                context: $context,
                platformCode: EisDefinition::CODE,
                routeProfileKey: $request->statusOnly ? $this->policy->statusDesktopRouteProfile : $this->policy->detailDesktopRouteProfile,
                refererUrl: 'https://zakupki.gov.ru/',
                expectedFilename: sprintf('eis-%s-%s.%s', $request->identity->value->value, $tab, $ext),
                allowDirect: $this->policy->detailDesktopAllowDirect,
                pollDeferSeconds: $this->policy->detailDesktopPollDeferSeconds,
                maxAttempts: $this->policy->detailDesktopMaxAttempts,
                taskKind: TaskKind::DetailPart->value,
                allowHtml: ! $isXml,
                expectedFormat: $ext,
                readingKey: $readingKey,
                readingContext: [
                    'stage' => $stage,
                    'part' => $tab,
                    'representation' => $ext,
                    'purpose' => $request->statusOnly ? StageCode::StatusRefresh->value : StageCode::Detail->value,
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
        $body = $outcome->response->body instanceof DecodedTextBody ? $outcome->response->body->utf8 : '';
        if (EisDefaultParsingRules::isVarnishEmptyResponse($outcome->response->status, $body)) {
            if ($useDesktop && $outcome->physicalRequestId !== null) {
                $this->desktopTransport->reject(
                    $outcome->physicalRequestId,
                    DesktopTaskError::VarnishEmpty->value,
                    'EIS detail response returned 0-byte body (Varnish cold cache).',
                );
            }
            CardDomHelper::logWarning('Вкладка карточки ЕИС вернула пустой 0-байтный ответ (холодный кэш Varnish), планируем повтор', [
                'reg_number' => $request->identity->value->value, 'tab' => $tab, 'retry_seconds' => $this->policy->varnishEmptyRetrySeconds,
            ]);

            return new FetchDeferred(
                reason: NetworkDeferralReason::DependencyUnavailable,
                retryAt: new RetryAt($context->dbNow()->value->add(new \DateInterval('PT'.$this->policy->varnishEmptyRetrySeconds.'S'))),
            );
        }
        $isWaf = in_array($outcome->response->status, EisDefaultParsingRules::WAF_HTTP_STATUSES, true)
            || EisDefaultParsingRules::isAnubisHtml($body);
        if ($isWaf || in_array($outcome->response->status, EisDefaultParsingRules::TRANSIENT_HTTP_STATUSES, true)
            || EisDefaultParsingRules::isTransientErrorHtml($body)) {
            if ($useDesktop && $outcome->physicalRequestId !== null) {
                $this->desktopTransport->reject(
                    $outcome->physicalRequestId,
                    $isWaf ? DesktopTaskError::AntibotOrHtmlPayload->value : DesktopTaskError::UpstreamErrorPage->value,
                    'EIS detail response rejected as WAF or transient HTML.',
                );
            }
            CardDomHelper::logWarning('Карточка ЕИС временно недоступна (WAF, техническое окно или сбой шлюза)', [
                'reg_number' => $request->identity->value->value, 'tab' => $tab, 'http_status' => $outcome->response->status,
            ]);

            return new FetchDeferred(reason: $isWaf ? NetworkDeferralReason::RateLimit : NetworkDeferralReason::DependencyUnavailable,
                retryAt: new RetryAt($context->dbNow()->value->add(new \DateInterval('PT'.EisDefaultParsingRules::WAF_RETRY_DELAY_SECONDS.'S'))));
        }

        if ($useDesktop) {
            $desktopTaskId = $outcome->physicalRequestId;
        }

        return $outcome->response;
    }

    /** @param list<ProcessUuid> $desktopTaskIds */
    private function settleDesktopTasks(array $desktopTaskIds, DetailFetchResult $outcome): void
    {
        if ($desktopTaskIds === [] || $this->desktopTransport === null) {
            return;
        }
        foreach ($desktopTaskIds as $taskId) {
            if ($outcome instanceof DetailFetched) {
                $this->desktopTransport->consume($taskId);
            } elseif ($outcome instanceof FetchItemRejected) {
                $this->desktopTransport->reject(
                    $taskId,
                    'detail_parse_rejected_'.$outcome->assessment->reason->value,
                    'Uploaded EIS detail HTML failed parsing: '.$outcome->assessment->reason->value,
                );
            }
        }
    }

    /** @param array<string,ResponseEnvelope> $responses */
    public function parse(DetailRequest $request, array $responses): DetailFetchResult
    {
        $plans = $this->planTabs($request);
        if ($plans instanceof FetchItemRejected) {
            return $plans;
        }

        return $this->parseTabs($request, $responses, $plans);
    }

    /**
     * @param  array<string,ResponseEnvelope>  $responses
     * @param  array<string,OutboundRequestPlan|null>  $plans
     */
    private function parseTabs(DetailRequest $request, array $responses, array $plans): DetailFetchResult
    {
        if (array_diff(array_keys($responses), array_keys($plans)) !== []) {
            throw new \InvalidArgumentException('Unexpected EIS response part.');
        }
        $parts = [];
        $common = new CommonInfoData;
        $parties = $documents = $events = [];
        $results = null;
        $title = $stage = '';
        foreach ($plans as $tab => $plan) {
            $section = match ($tab) {
                CardTab::CommonInfo->value => 'attributes', CardTab::Documents->value => 'documents',
                CardTab::EventJournal->value => 'events', CardTab::SupplierResults->value => 'results',
                default => throw new \LogicException('Unknown EIS tab.'),
            };
            $response = $responses[$tab] ?? null;
            $body = $response?->body instanceof DecodedTextBody ? $response->body->utf8 : '';
            $hash = ContentHash::of($body);
            $partHash = $hash;
            $fetchedAt = new \DateTimeImmutable;
            if ($plan === null) {
                if ($response !== null) {
                    throw new \InvalidArgumentException('Response supplied for inapplicable EIS part.');
                }
                $parts[] = new SnapshotPart($section, Completeness::NotApplicable, false, $hash, $fetchedAt);

                continue;
            }
            $rules = $this->rules ?? EisDefaultParsingRules::detail();
            if ($response === null || $response->status !== 200 || $body === ''
                || strlen($body) > $this->policy->endpoints->get(EndpointKey::Card->value)->profile->maxTextBytes
                || ! preg_match(EisDefaultParsingRules::DETAIL_CONTENT_TYPE_REGEX, $response->header('content-type') ?? '')) {
                CardDomHelper::logWarning('Вкладка карточки ЕИС вернула недоступный HTTP-ответ', [
                    'reg_number' => $request->identity->value->value,
                    'tab' => $tab,
                    'section' => $section,
                    'http_status' => $response?->status,
                    'content_type' => $response?->header('content-type'),
                    'body_bytes' => strlen($body),
                ]);
                $parts[] = new SnapshotPart($section, Completeness::Unavailable, true, $hash, $fetchedAt);

                continue;
            }
            $notFoundMarkers = $rules->envelope !== null ? $rules->envelope->notFoundMarkers : [];
            if (EisDefaultParsingRules::matchesNotFoundMarkers($body, $notFoundMarkers)) {
                return new FetchItemRejected(ItemFailureReason::ContractRejected,
                    new ResponseAssessment(Completeness::Unavailable, AssessmentReason::InvalidResponse, $hash, failureScope: FailureScope::Item));
            }
            $dom = new Crawler($body);
            $identity = CardDomHelper::firstMatching($dom, $rules->envelope?->numberSelectors, '.cardMainInfo__purchaseLink');
            if ($identity->count() !== 1) {
                CardDomHelper::logWarning('На вкладке карточки ЕИС отсутствует уникальный идентификатор закупки (partial)', [
                    'reg_number' => $request->identity->value->value,
                    'tab' => $tab,
                    'section' => $section,
                    'http_status' => $response->status,
                    'identity_matches' => $identity->count(),
                    'body_bytes' => strlen($body),
                ]);
                $parts[] = new SnapshotPart($section, Completeness::Partial, true, $hash, $fetchedAt);

                continue;
            }
            if (trim(preg_replace('/^№\\s*/u', '', trim($identity->text())) ?? '') !== $request->identity->value->value) {
                return new FetchItemRejected(ItemFailureReason::ContractRejected,
                    new ResponseAssessment(Completeness::Unavailable, AssessmentReason::IdentityMismatch, $hash));
            }
            $partiesComplete = false;
            try {
                [$complete, $count, $partHash] = match ($tab) {
                    CardTab::CommonInfo->value => $this->parseCommonInfoTab($dom, $fetchedAt, $common, $parties, $title, $stage, $parts, $partiesComplete),
                    CardTab::Documents->value => [...$this->parseDocumentsTab($dom, $request, $documents), $partHash],
                    CardTab::EventJournal->value => [...$this->parseEventJournalTab($dom, $events), $partHash],
                    default => [...$this->parseSupplierResultsTab($dom, $results), $partHash],
                };
            } catch (\InvalidArgumentException|\UnexpectedValueException $failure) {
                CardDomHelper::logWarning('Вкладка карточки ЕИС отклонена строгим контрактом парсера', [
                    'reg_number' => $request->identity->value->value,
                    'tab' => $tab,
                    'exception' => $failure::class,
                    'file' => basename($failure->getFile()),
                    'line' => $failure->getLine(),
                    'error_message' => $failure->getMessage(),
                ]);
                $scope = $tab === CardTab::Documents->value && $failure instanceof \InvalidArgumentException
                    ? FailureScope::Item
                    : FailureScope::Adapter;

                return new FetchItemRejected(ItemFailureReason::ContractRejected,
                    new ResponseAssessment(Completeness::Unavailable, AssessmentReason::SchemaMismatch, $hash, failureScope: $scope));
            }
            if (! $complete || ($tab === CardTab::CommonInfo->value && ! $partiesComplete)) {
                CardDomHelper::logWarning('Вкладка карточки ЕИС разобрана частично (partial)', [
                    'reg_number' => $request->identity->value->value,
                    'tab' => $tab,
                    'section' => $section,
                    'complete' => $complete,
                    'count' => $count,
                ]);
            }
            $parts[] = new SnapshotPart($section, $complete ? ($count === 0 ? Completeness::CompleteEmpty : Completeness::Complete) : Completeness::Partial, true, $partHash, $fetchedAt);
        }

        return new DetailFetched(new ProcurementSnapshot($request->identity, $title, $stage, $parties, $common->items,
            $common->financingRows, $documents, $parts, $common->extension, events: $events, results: $results, initialPrice: $common->initialPrice, regionCode: $common->regionCode, lots: $common->lots));
    }

    /**
     * @param  list<PartyData>  $parties
     * @param  list<SnapshotPart>  $parts
     * @return array{0: bool, 1: int, 2: ContentHash}
     */
    private function parseCommonInfoTab(
        Crawler $dom,
        \DateTimeImmutable $fetchedAt,
        CommonInfoData &$common,
        array &$parties,
        string &$title,
        string &$stage,
        array &$parts,
        bool &$partiesComplete,
    ): array {
        $rules = $this->rules ?? EisDefaultParsingRules::detail();
        $snapshot = $this->parser->commonInfo($dom, strict: true);
        $common = $snapshot->commonInfo;
        $parties = $snapshot->parties;
        $complete = $snapshot->authorizesCommonInfoReconciliation();
        $titleNode = CardDomHelper::firstMatching($dom, $rules->envelope?->titleSelectors, '.cardMainInfo__purchaseObject');
        if ($titleNode->count() !== 1) {
            $titleNode = $dom->filter('.cardMainInfo__section')
                ->reduce(static fn (Crawler $s): bool => $s->filter('.cardMainInfo__title')->count() === 1
                    && trim($s->filter('.cardMainInfo__title')->text()) === 'Объект закупки')
                ->filter('.cardMainInfo__content');
        }
        $stageNode = CardDomHelper::firstMatching($dom, $rules->envelope?->statusSelectors, '.cardMainInfo__state');
        $title = $titleNode->count() === 1 ? trim($titleNode->text()) : '';
        if ($title === '' && isset($common->items[0])) {
            $title = trim($common->items[0]->name);
        }
        $stage = $stageNode->count() === 1 ? trim($stageNode->text()) : '';
        $complete = $complete && $title !== '' && $stage !== '';
        $partiesNode = CardDomHelper::firstMatching($dom, $rules->parties?->customerSectionSelectors, 'section.organizations-block table.parties-table');
        $partiesComplete = $snapshot->partiesComplete && ($parties !== [] || $partiesNode->count() === 1);
        $partHash = ContentHash::of(json_encode([$title, $stage, $common, $parties], JSON_THROW_ON_ERROR));
        $parts[] = new SnapshotPart('parties', $partiesComplete
            ? ($parties === [] ? Completeness::CompleteEmpty : Completeness::Complete)
            : Completeness::Partial, true, $partHash, $fetchedAt);

        return [$complete, 1, $partHash];
    }

    /**
     * @param  list<DocumentReference>  $documents
     * @return array{0: bool, 1: int}
     */
    private function parseDocumentsTab(Crawler $dom, DetailRequest $request, array &$documents): array
    {
        $snapshot = $this->parser->documents($dom, strict: true);
        $complete = $snapshot->authorizesReconciliation();
        foreach ($snapshot->documents as $document) {
            if ($document->sourceUrl === null || $document->externalId === null || $document->title === '') {
                $complete = false;

                continue;
            }
            $documents[] = new DocumentReference($request->identity, $document->externalId, $document->title, new SafeUrl($document->sourceUrl),
                new SourceDocumentKey(json_encode(
                    ['attachment', $request->identity->type->value, $request->identity->value->value, $document->externalId], JSON_THROW_ON_ERROR), 1),
                kind: $document->kind);
        }

        return [$complete, count($documents)];
    }

    /**
     * @param  list<JournalEntryData>  $events
     * @return array{0: bool, 1: int}
     */
    private function parseEventJournalTab(Crawler $dom, array &$events): array
    {
        $rules = $this->rules ?? EisDefaultParsingRules::detail();
        $events = $this->parser->eventJournal($dom, strict: true);
        $count = count($events);
        $rows = CardDomHelper::firstMatching($dom, $rules->eventJournal?->rowSelectors, 'table#event tbody tr');
        $complete = $rows->count() > 0
            ? $rows->count() === $count
            : ($dom->filter('table#event')->count() === 1 && $count === 0);

        return [$complete, $count];
    }

    /**
     * @param-out SupplierResultsData  $results
     *
     * @return array{0: bool, 1: int}
     */
    private function parseSupplierResultsTab(Crawler $dom, ?SupplierResultsData &$results): array
    {
        $rules = $this->rules ?? EisDefaultParsingRules::detail();
        $results = $this->parser->supplierResults($dom, strict: true);
        $count = count($results->bids);
        // An unrecognized/empty layout is partial, never an implicit NotApplicable.
        $tables = CardDomHelper::firstMatching($dom, $rules->supplierResults?->containerSelectors, 'div[id^="supplier-def-result-participant-table-"] table.tableBlock');
        $rows = $tables->count() > 0
            ? CardDomHelper::firstMatching($tables, $rules->supplierResults?->participantRowSelectors, 'tbody tr')->count()
            : 0;
        $failedReason = mb_strtolower(CardDomHelper::readDefinitionValue($dom, 'Основание признания торгов несостоявшимися', $rules->dom) ?? '');
        $noBidsExpected = false;
        foreach (EisDefaultParsingRules::NO_BIDS_EXPECTED_PHRASES as $phrase) {
            if (str_contains($failedReason, $phrase)) {
                $noBidsExpected = true;
                break;
            }
        }
        // Многолотовые таблицы результатов допустимы только при наличии явного lotNumber/lotGuid
        // на каждой заявке и отсутствии неоднозначности (>1 победителя) внутри одного лота.
        $hasExplicitLotIdentity = $results->bids !== []
            && array_all($results->bids, static fn (BidData $bid): bool => $bid->lotNumber !== null || $bid->lotGuid !== null);
        $ambiguous = ($tables->count() > 1 && ! $hasExplicitLotIdentity) || $results->hasMultipleWinners();
        $complete = ! $ambiguous && $results->protocol !== null && $rows === $count
            && ($count > 0 || $results->protocol->type === ProtocolType::Failed->value || $noBidsExpected);

        return [$complete, $count];
    }

    /**
     * Переключаемый XML-источник карточки (`printForm/viewXml.html`) для стадий `common-info` и `documents`.
     * Возвращает `null` в режиме `xml_with_html_fallback`, если XML неполный или недоступен — тогда вызывается HTML-ветка.
     */
    private function tryFetchPartFromXml(
        DetailRequest $request,
        string $part,
        ExecutionContext|OutboundExecutionContext $context,
    ): ?DetailFetchResult {
        $endpoint = $this->policy->endpoints->get(EndpointKey::Card->value);
        $xmlUrl = new SafeUrl(
            'https://zakupki.gov.ru/epz/order/notice/printForm/viewXml.html?regNumber='
            .rawurlencode($request->identity->value->value)
        );
        $plan = new OutboundRequestPlan(
            new ProcessUuid((string) Str::uuid()),
            $this->targetId,
            'GET',
            $xmlUrl,
            $endpoint->profile,
            $request->statusOnly ? TrafficClass::StatusRefresh : TrafficClass::Detail,
            IdempotencyClass::ReadOnly,
        );
        $desktopTaskId = null;
        $response = $this->executePlan($plan, 'view-xml', $request, $context, $desktopTaskId);
        if (! $response instanceof ResponseEnvelope) {
            // Do not silently swallow transport/capacity/pause/cooldown outcomes into HTML fallback.
            return $response;
        }
        $body = $response->body instanceof DecodedTextBody ? $response->body->utf8 : '';
        // Не-200 (например, у старого извещения нет печатной XML-формы) — сбой источника, а не схемы.
        $parsed = $response->status === 200
            ? (new EisXmlNoticeParser)->parseOrFailure($body, $request->identity, $this->policy->documentHosts)
            : null;
        if (! is_array($parsed)) {
            $reason = $parsed?->assessmentReason() ?? AssessmentReason::InvalidResponse;
            $code = $parsed !== null ? FailureNode::code($parsed) : 'crawl.http_status';
            $isRetryableHttpStatus = $response->status === 408 || ($response->status >= 500 && $response->status < 600);
            $isRetryable = $parsed?->recovery() === FailureRecovery::Retry || $isRetryableHttpStatus;
            CardDomHelper::logWarning('XML-печатная форма ЕИС не разобрана', [
                'reg_number' => $request->identity->value->value,
                'part' => $part,
                'http_status' => $response->status,
                'reason' => $code,
                'recovery' => $parsed?->recovery()->value ?? ($isRetryableHttpStatus ? FailureRecovery::Retry->value : 'fallback'),
                'alert_signal' => $parsed?->recovery() === FailureRecovery::Escalate ? 'eis_xml_unexpected_schema' : null,
                'html_fallback' => $this->policy->detailSourceMode !== DetailSourceMode::Xml->value,
            ]);
            if ($this->policy->detailSourceMode === DetailSourceMode::Xml->value && $isRetryable) {
                $retry = new FetchDeferred(
                    reason: NetworkDeferralReason::DependencyUnavailable,
                    retryAt: new RetryAt($context->dbNow()->value->add(new \DateInterval('PT'.EisDefaultParsingRules::WAF_RETRY_DELAY_SECONDS.'S'))),
                );
                if ($desktopTaskId !== null && $this->desktopTransport !== null) {
                    $this->desktopTransport->reject($desktopTaskId, DesktopTaskError::UpstreamErrorPage->value, 'Retryable EIS XML parse failure: '.$code);
                }

                return $retry;
            }
            $outcome = new FetchItemRejected(
                ItemFailureReason::ContractRejected,
                new ResponseAssessment(Completeness::Unavailable, $reason, ContentHash::of($body)),
            );
            $this->settleDesktopTasks($desktopTaskId !== null ? [$desktopTaskId] : [], $outcome);

            return $this->policy->detailSourceMode === DetailSourceMode::Xml->value ? $outcome : null;
        }

        // A status observation requires only the verified identity, title and stage.
        $attributesComplete = $request->statusOnly
            ? $parsed['stageConfirmed'] && trim($parsed['title']) !== ''
            : $parsed['complete'];
        $needsHtml = ! $attributesComplete || (! $request->statusOnly
            && (! $parsed['partiesComplete'] || ! $parsed['itemsComplete'] || ! $parsed['financingComplete']));
        if ($part === CardTab::CommonInfo->value && $needsHtml && $this->policy->detailSourceMode === DetailSourceMode::XmlWithHtmlFallback->value) {
            if ($desktopTaskId !== null && $this->desktopTransport !== null) {
                $this->desktopTransport->consume($desktopTaskId);
            }

            return null;
        }

        if ($part === CardTab::Documents->value && ! $parsed['documentsComplete'] && $this->policy->detailSourceMode === DetailSourceMode::XmlWithHtmlFallback->value) {
            if ($desktopTaskId !== null && $this->desktopTransport !== null) {
                $this->desktopTransport->consume($desktopTaskId);
            }

            return null;
        }

        $fetchedAt = new \DateTimeImmutable;
        $hash = ContentHash::of($body);
        if ($part === CardTab::CommonInfo->value) {
            // A responsible organization alone cannot replace a previously observed customer.
            $rolesComplete = $parsed['partiesComplete']
                && array_any($parsed['parties'], static fn (PartyData $party): bool => $party->role === ProcurementPartyRole::Customer)
                && array_any($parsed['parties'], static fn (PartyData $party): bool => $party->role === ProcurementPartyRole::Placer);
            $parts = [
                new SnapshotPart('attributes', $attributesComplete ? Completeness::Complete : Completeness::Partial, true, $hash, $fetchedAt),
                new SnapshotPart('source_stage', $parsed['stageConfirmed'] ? Completeness::Complete : Completeness::Partial, $request->statusOnly, $hash, $fetchedAt),
                new SnapshotPart('extension', Completeness::Partial, false, $hash, $fetchedAt),
                new SnapshotPart('parties', $rolesComplete ? Completeness::Complete : Completeness::Partial,
                    ! $request->statusOnly && ! $parsed['partiesComplete'], $hash, $fetchedAt),
                new SnapshotPart('items', $parsed['itemsComplete'] ? ($parsed['commonInfo']->items === [] ? Completeness::CompleteEmpty : Completeness::Complete) : Completeness::Partial, false, $hash, $fetchedAt),
                new SnapshotPart('financing', $parsed['financingComplete'] ? ($parsed['commonInfo']->financingRows === [] ? Completeness::CompleteEmpty : Completeness::Complete) : Completeness::Partial, false, $hash, $fetchedAt),
            ];
            $outcome = new DetailFetched(new ProcurementSnapshot(
                identity: $request->identity,
                title: $parsed['title'],
                sourceStage: $parsed['stageConfirmed'] ? $parsed['stage'] : '',
                parties: $parsed['parties'],
                items: $parsed['commonInfo']->items,
                financing: $parsed['commonInfo']->financingRows,
                documents: [],
                parts: $parts,
                extension: $parsed['commonInfo']->extension,
                initialPrice: $parsed['commonInfo']->initialPrice,
                regionCode: $parsed['commonInfo']->regionCode,
                lots: $parsed['commonInfo']->lots,
            ), desktopTaskId: $desktopTaskId);
        } else {
            $docCompleteness = $parsed['documentsComplete']
                ? ($parsed['documents'] === [] ? Completeness::CompleteEmpty : Completeness::Complete)
                : Completeness::Partial;
            $outcome = new DetailFetched(new ProcurementSnapshot(
                identity: $request->identity,
                title: '',
                sourceStage: '',
                parties: [],
                items: [],
                financing: [],
                documents: $parsed['documents'],
                parts: [new SnapshotPart('documents', $docCompleteness, true, $hash, $fetchedAt)],
                extension: null,
                initialPrice: null,
            ), desktopTaskId: $desktopTaskId);
        }

        return $outcome;
    }
}
