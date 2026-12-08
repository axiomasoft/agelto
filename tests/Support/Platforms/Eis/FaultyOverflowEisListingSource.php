<?php

declare(strict_types=1);

namespace Tests\Support\Platforms\Eis;

use App\Dto\Platforms\Eis\EisListingCursor;
use App\Dto\Platforms\Eis\EisListingFilter;
use App\Dto\Platforms\Eis\EisListingProbeFilter;
use App\Dto\Platforms\Eis\EisPolicy;
use App\Dto\Procurement\Acquisition\Fetch\ProcurementSummaries;
use App\Dto\Procurement\Acquisition\Listing\ListingFetchResult;
use App\Dto\Procurement\Acquisition\Listing\ListingPage;
use App\Dto\Procurement\Acquisition\Listing\ListingRequest;
use App\Dto\Procurement\Network\Control\OutboundExecutionContext;
use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Network\Http\DecodedTextBody;
use App\Dto\Procurement\Network\Http\ResponseEnvelope;
use App\Dto\Procurement\Platform\Diagnostics\ExpectedResource;
use App\Dto\Procurement\Platform\Diagnostics\ResponseAssessment;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Platform\AssessmentReason;
use App\Enums\Procurement\Platform\Completeness;
use App\Enums\Procurement\Platform\FailureScope;
use App\Enums\Procurement\Platform\TerminalProof;
use App\Exceptions\Procurement\Crawler\OutboundRequestDeadlineExceeded;
use App\Exceptions\Procurement\Crawler\SourceResponseLimitExceeded;
use App\Services\Platforms\Eis\Csv\EisCsvParser;
use App\Services\Platforms\Eis\Csv\EisSummaryParser;
use App\Services\Platforms\Eis\EisDefaultParsingRules;
use App\Services\Platforms\Eis\EisListingSource;
use App\Services\Platforms\Eis\EisSourceClock;
use App\Services\Procurement\Platform\Contracts\ListingSource;
use App\Services\Procurement\Platform\Contracts\PlatformOutbound;
use App\Services\Procurement\Platform\Contracts\ResponseValidator;

/** Static faulty adapter fixture missing the block-size overflow guard for contract mutation testing. */
final readonly class FaultyOverflowEisListingSource implements ListingSource, ResponseValidator
{
    private EisListingSource $delegate;

    public function __construct(
        private EisPolicy $policy,
        PlatformOutbound $outbound,
        ProcessUuid $targetId,
    ) {
        $this->delegate = new EisListingSource($this->policy, $outbound, $targetId);
    }

    public function assess(ResponseEnvelope $response, ExpectedResource $expected): ResponseAssessment
    {
        if (! $expected->request instanceof ListingRequest) {
            throw new \InvalidArgumentException('Listing validator requires a listing request.');
        }

        return $this->parse($expected->request, $response)->assessment;
    }

    public function plan(ListingRequest $request): OutboundRequestPlan
    {
        return $this->delegate->plan($request);
    }

    public function fetch(ListingRequest $request, ExecutionContext|OutboundExecutionContext $context): ListingFetchResult
    {
        return $this->delegate->fetch($request, $context);
    }

    public function parse(ListingRequest $request, ResponseEnvelope $response, ExecutionContext|OutboundExecutionContext|null $context = null): ListingPage
    {
        $filter = $request->filter;
        if ($request->registry !== 'fz44' || (! $filter instanceof EisListingFilter && ! $filter instanceof EisListingProbeFilter)) {
            throw new \InvalidArgumentException('EIS registry/filter mismatch.');
        }

        $cursor = EisListingCursor::decode($request->cursor);
        $body = $response->body instanceof DecodedTextBody ? $response->body->utf8 : '';
        $hash = ContentHash::of($body);
        $invalid = static fn (AssessmentReason $reason, int $rows = 0, ?FailureScope $failureScope = null): ListingPage => new ListingPage(
            new ProcurementSummaries([]),
            $rows,
            new ResponseAssessment(Completeness::Partial, $reason, $hash, failureScope: $failureScope),
            TerminalProof::None,
            null,
        );

        $rules = EisDefaultParsingRules::listing();
        if ($response->status !== 200 || ! preg_match(EisDefaultParsingRules::LISTING_CONTENT_TYPE_REGEX, $response->header('content-type') ?? '') || $body === '') {
            return $invalid(AssessmentReason::InvalidResponse);
        }

        $count = 0;

        try {
            $batch = (new EisCsvParser(dialect: $rules->csvDialect))->parseBatch($body);
            $count = $batch['records'];
            if ($batch['header'] === null || array_diff(EisDefaultParsingRules::LISTING_REQUIRED_HEADERS, $batch['header']) !== []) {
                return $invalid(AssessmentReason::SchemaMismatch, $count);
            }

            // Intentionally omit `if ($count > $this->policy->blockSize)` to prove the contract kit detects missing overflow protection.
            $parser = new EisSummaryParser(new EisSourceClock($this->policy->sourceTimezone->getName()), $rules);
            $summaries = array_map(static fn (array $row) => $parser->parse($row), $batch['rows']);
        } catch (SourceResponseLimitExceeded|OutboundRequestDeadlineExceeded) {
            return $invalid(AssessmentReason::Overflow);
        } catch (\UnexpectedValueException|\InvalidArgumentException) {
            return $invalid(AssessmentReason::SchemaMismatch, $count);
        }

        $items = new ProcurementSummaries($summaries);
        $terminal = $count === 0 ? TerminalProof::SemanticEmpty : ($count < $this->policy->blockSize ? TerminalProof::ShortPage : TerminalProof::None);

        return new ListingPage(
            $items,
            $count,
            new ResponseAssessment(
                $count === 0 ? Completeness::CompleteEmpty : Completeness::Complete,
                $count === 0 ? AssessmentReason::Empty : AssessmentReason::Valid,
                $hash,
            ),
            $terminal,
            $terminal === TerminalProof::None ? $cursor->next($this->policy->blockSize)->envelope() : null,
        );
    }
}
