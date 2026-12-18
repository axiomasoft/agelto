<?php

declare(strict_types=1);

use App\Dto\Platforms\Eis\EisListingCursor;
use App\Dto\Platforms\Eis\EisPolicy;
use App\Dto\Procurement\Acquisition\Detail\DetailFetched;
use App\Dto\Procurement\Acquisition\Detail\DetailRequest;
use App\Dto\Procurement\Acquisition\Fetch\FetchDeferred;
use App\Dto\Procurement\Acquisition\Listing\ListingFetched;
use App\Dto\Procurement\Acquisition\Listing\ListingRequest;
use App\Dto\Procurement\Network\Http\ResponseEnvelope;
use App\Dto\Procurement\Network\Outcome\TransportSucceeded;
use App\Enums\Procurement\Network\NetworkDeferralReason;
use App\Enums\Procurement\Platform\AssessmentReason;
use App\Enums\Procurement\Platform\Completeness;
use App\Enums\Procurement\Platform\TerminalProof;
use App\Services\Platforms\Eis\Card\EisCardCatalog;
use App\Services\Platforms\Eis\Card\EisDetailParser;
use App\Services\Platforms\Eis\EisDetailSource;
use App\Services\Platforms\Eis\EisListingPartitioner;
use App\Services\Procurement\Network\ResponseDecoder;
use PHPUnit\Framework\Assert;
use Symfony\Component\DomCrawler\Crawler;
use Tests\Support\Platforms\Contract\ContractRuntime;
use Tests\Support\Platforms\Contract\FixtureCorpus;
use Tests\Support\Platforms\Contract\RecordingOutbound;
use Tests\Support\Platforms\Eis\EisContractManifest;
use Tests\Support\Platforms\Eis\EisDetailFixtures;
use Tests\Support\ProcessCore\ContractFixtures;

function eisReplayBody(string $file): string
{
    $body = file_get_contents(base_path('tests/Fixtures/Platforms/Eis/Replay/'.$file));
    Assert::assertIsString($body);

    return $body;
}

function eisReplayResponse(string $file, int $status = 200): TransportSucceeded
{
    $response = ContractRuntime::response(eisReplayBody($file), str_ends_with($file, '.csv') ? 'text/csv' : 'text/html');

    return new TransportSucceeded(new ResponseEnvelope($status, $response->headers, $response->body, $response->wireBytes, $response->decodedBytes));
}

test('HTML выдачи вместо экспорта не подтверждает пустую страницу ЕИС', function (): void {
    $outbound = new RecordingOutbound([eisReplayResponse('listing.html')]);
    $result = EisContractManifest::listing($outbound)->fetch(EisContractManifest::request(), ContractRuntime::context());

    Assert::assertInstanceOf(ListingFetched::class, $result);
    expect($result->page->assessment->reason)->toBe(AssessmentReason::InvalidResponse)
        ->and($result->page->assessment->usable())->toBeFalse()
        ->and($result->page->terminalProof)->toBe(TerminalProof::None)
        ->and($result->page->summaries->items)->toBe([]);
});

test('выгрузка 44-ФЗ ведёт к карточке с тем же номером и полной таблицей', function (): void {
    $outbound = new RecordingOutbound([eisReplayResponse('listing.csv'), eisReplayResponse('card-44fz.html')]);
    $context = ContractRuntime::context();
    $filter = EisContractManifest::request()->filter;
    $cursor = new EisListingCursor('2025-01-14', 'publish', 0, null, $filter->fingerprint());
    $listing = EisContractManifest::listing($outbound)->fetch(new ListingRequest('fz44', $filter, $cursor->envelope()), $context);
    Assert::assertInstanceOf(ListingFetched::class, $listing);
    expect($listing->page->assessment->reason)->toBe(AssessmentReason::Valid)
        ->and($listing->page->terminalProof)->toBe(TerminalProof::ShortPage)
        ->and($listing->page->summaries->items)->toHaveCount(1);

    $summary = $listing->page->summaries->items[0];
    $html = new Crawler(eisReplayBody('listing.html'), 'https://zakupki.gov.ru/');
    $link = $html->filter('.registry-entry__header-mid__number a');
    expect($link->text())->toBe('№ '.$summary->identity->value->value);
    $request = new DetailRequest('fz44', $summary->identity, $summary->detailLocator);
    $cards = new EisDetailSource(new EisPolicy(config()), (new EisCardCatalog)->routes(), app(EisDetailParser::class), $outbound, ContractFixtures::id());
    $detail = $cards->fetchPart($request, 'common-info', $context);

    Assert::assertInstanceOf(DetailFetched::class, $detail);
    expect($outbound->plans)->toHaveCount(2)
        ->and($outbound->plans[1]->url->reveal())->toBe($link->link()->getUri())
        ->and($detail->snapshot->complete())->toBeTrue()
        ->and($detail->snapshot->title)->toBe($summary->title)
        ->and($detail->snapshot->sourceStage)->toBe('Подача заявок')
        ->and($detail->snapshot->items)->toHaveCount(1)
        ->and($detail->snapshot->items[0]->classifierCodeOkpd2)->toBe('18.11.10.000')
        ->and($detail->snapshot->items[0]->totalCost)->toBe('597960.00')
        ->and($detail->snapshot->financing[0]->amount)->toBe($summary->initialPrice);
});

test('detail_part_partial сохраняет видимые позиции без разрешения сверки всей карточки', function (): void {
    $full = str_replace('Итого (31 записей)', 'Итого (2 записи)', eisReplayBody('detail_part_partial.html'));
    $outbound = new RecordingOutbound([
        eisReplayResponse('detail_part_partial.html'),
        new TransportSucceeded(ContractRuntime::response($full, 'text/html')),
    ]);
    $result = EisContractManifest::detail($outbound)->fetchPart(EisDetailFixtures::request(), 'common-info', ContractRuntime::context());

    Assert::assertInstanceOf(DetailFetched::class, $result);
    expect($result->snapshot->complete())->toBeFalse()
        ->and(array_column($result->snapshot->parts, 'completeness', 'name'))->toMatchArray([
            'attributes' => Completeness::Partial, 'parties' => Completeness::CompleteEmpty,
        ])
        ->and(array_column($result->snapshot->items, 'totalCost'))->toBe(['5500.00', '2000.00'])
        ->and($result->snapshot->financing)->toHaveCount(3);

    $corrected = EisContractManifest::detail($outbound)->fetchPart(EisDetailFixtures::request(), 'common-info', ContractRuntime::context());
    Assert::assertInstanceOf(DetailFetched::class, $corrected);
    expect($corrected->snapshot->complete())->toBeTrue();
});

test('ЕИС повторяет запрос листинга и карточки после временного ответа', function (string $file, NetworkDeferralReason $reason, int $seconds, int $status = 200): void {
    $now = new DateTimeImmutable('2026-10-31T12:00:00Z');
    $context = ContractRuntime::context($now);
    $outbound = new RecordingOutbound([eisReplayResponse($file, $status), eisReplayResponse($file, $status),
        eisReplayResponse('listing.csv'), eisReplayResponse('card-44fz.html')]);
    $filter = EisContractManifest::request()->filter;
    $cursor = new EisListingCursor('2025-01-14', 'publish', 0, null, $filter->fingerprint());
    $request = new ListingRequest('fz44', $filter, $cursor->envelope());
    $listing = EisContractManifest::listing($outbound)->fetch($request, $context);
    $detail = EisContractManifest::detail($outbound)->fetchPart(EisDetailFixtures::request(), 'common-info', $context);

    foreach ([$listing, $detail] as $result) {
        Assert::assertInstanceOf(FetchDeferred::class, $result);
        expect($result->reason)->toBe($reason)
            ->and($result->retryAt->value->getTimestamp())->toBe($now->getTimestamp() + $seconds);
    }
    expect($outbound->plans)->toHaveCount(2);
    $retry = ContractRuntime::context($now->modify("+{$seconds} seconds"));
    $page = EisContractManifest::listing($outbound)->fetch($request, $retry);
    $card = EisContractManifest::detail($outbound)->fetchPart(EisDetailFixtures::request(), 'common-info', $retry);
    Assert::assertInstanceOf(ListingFetched::class, $page);
    Assert::assertInstanceOf(DetailFetched::class, $card);
    expect($page->page->assessment->usable())->toBeTrue()
        ->and($card->snapshot->complete())->toBeTrue()
        ->and($outbound->plans[2]->url->reveal())->toBe($outbound->plans[0]->url->reveal())
        ->and($outbound->plans[3]->url->reveal())->toBe($outbound->plans[1]->url->reveal());
})->with([
    ['empty.html', NetworkDeferralReason::RateLimit, 60, 429],
    ['empty.html', NetworkDeferralReason::DependencyUnavailable, 60, 503],
    ['empty.html', NetworkDeferralReason::DependencyUnavailable, 60, 504],
    ['challenge.html', NetworkDeferralReason::RateLimit, 60],
    ['maintenance.html', NetworkDeferralReason::DependencyUnavailable, 60],
    ['empty.html', NetworkDeferralReason::DependencyUnavailable, 4],
]);

test('ЕИС отличает пустой экспорт с заголовком от обрезанной строки', function (string $file, AssessmentReason $reason, TerminalProof $proof, Completeness $state): void {
    $csv = FixtureCorpus::read(EisContractManifest::CSV.$file);
    $page = EisContractManifest::listing()->parse(EisContractManifest::request(), ContractRuntime::response($csv, 'text/csv'));

    expect($page->assessment->reason)->toBe($reason)
        ->and($page->assessment->completeness)->toBe($state)
        ->and($page->terminalProof)->toBe($proof)
        ->and($page->nextCursor)->toBeNull()
        ->and($page->summaries->items)->toBe([]);
})->with([
    ['neutral-empty.csv', AssessmentReason::Empty, TerminalProof::SemanticEmpty, Completeness::CompleteEmpty],
    ['contract-truncated.csv', AssessmentReason::SchemaMismatch, TerminalProof::None, Completeness::Partial],
]);

test('декодер ЕИС сохраняет номер и кавычки CSV в обеих кодировках', function (bool $bom): void {
    $csv = FixtureCorpus::read(EisContractManifest::CSV.'neutral-valid.csv');
    $bytes = $bom ? "\xEF\xBB\xBF".$csv : mb_convert_encoding($csv, 'Windows-1251', 'UTF-8');
    $type = $bom ? 'text/csv' : 'text/csv; charset=windows-1251';
    $body = (new ResponseDecoder)->decode($bytes, $type, (new EisPolicy(config()))->endpoints->get('listing')->profile);
    $response = new ResponseEnvelope(200, ['Content-Type' => [$type]], $body, strlen($bytes), strlen($bytes));
    $page = EisContractManifest::listing()->parse(EisContractManifest::request(), $response);
    expect($page->terminalProof)->toBe(TerminalProof::ShortPage)
        ->and($page->summaries->items[0]->identity->value->value)->toBe('00042')
        ->and($page->summaries->items[0]->title)->toBe('Работы; дорожные');
})->with(['UTF-8 BOM' => true, 'Windows-1251' => false]);

test('последний блок ЕИС закрывает короткую страницу или требует разбиения по цене', function (): void {
    config(['platforms.eis.block_size' => 2, 'platforms.eis.listing_bounds.max_blocks' => 3]);
    $filter = EisContractManifest::request()->filter;
    $cursor = new EisListingCursor('2026-10-31', 'publish', 0, 200000000, $filter->fingerprint(), firstRow: 3, blockSize: 2);
    $source = EisContractManifest::listing();
    $csv = FixtureCorpus::read(EisContractManifest::CSV.'neutral-valid.csv');
    [, $row] = explode("\n", trim($csv));
    $full = rtrim($csv)."\n".str_replace('00042', '00043', $row);
    $page = $source->parse(new ListingRequest('fz44', $filter, $cursor->envelope()), ContractRuntime::response($full, 'text/csv'));
    Assert::assertNotNull($page->nextCursor);
    expect($page->terminalProof)->toBe(TerminalProof::None)
        ->and(EisListingCursor::decode($page->nextCursor)->firstRow)->toBe(5);

    $last = new ListingRequest('fz44', $filter, $page->nextCursor, [$page->summaries->digest(false)]);
    parse_str((string) parse_url($source->plan($last)->url->reveal(), PHP_URL_QUERY), $query);
    $short = $source->parse($last, ContractRuntime::response(str_replace('00042', '00044', $csv), 'text/csv'));
    expect($query)->toMatchArray(['from' => '5', 'to' => '6'])
        ->and($short->terminalProof)->toBe(TerminalProof::ShortPage)
        ->and($short->nextCursor)->toBeNull();

    $overflow = $source->parse($last, ContractRuntime::response(str_replace(['00042', '00043'], ['00044', '00045'], $full), 'text/csv'));
    expect($overflow->assessment->reason)->toBe(AssessmentReason::Overflow)
        ->and($overflow->terminalProof)->toBe(TerminalProof::None)
        ->and($overflow->nextCursor)->toBeNull();
    $split = (new EisListingPartitioner)->split($last->cursor, 1);
    [$left, $right] = array_map(EisListingCursor::decode(...), $split->children);
    expect([$left->firstRow, $right->firstRow])->toBe([1, 1])
        ->and([$left->lowCents, $right->highCents])->toBe([$cursor->lowCents, $cursor->highCents])
        ->and($right->lowCents)->toBe($left->highCents + 1);
});

test('ЕИС сохраняет обе группы документов и не подтверждает пустоту после смены разметки или входа', function (): void {
    $html = eisReplayBody('documents-44fz.html');
    $redirect = new ResponseEnvelope(302, ['location' => ['/login']], ContractRuntime::response('', 'text/html')->body, 0, 0);
    $outbound = new RecordingOutbound([
        eisReplayResponse('documents-44fz.html'),
        new TransportSucceeded(ContractRuntime::response(str_replace('blockFilesTabDocs', 'newFiles', $html), 'text/html')),
        new TransportSucceeded($redirect),
        new TransportSucceeded(ContractRuntime::response(FixtureCorpus::read(EisContractManifest::CARD.'contract-login.html'), 'text/html')),
    ]);
    $source = EisContractManifest::detail($outbound);
    foreach ([Completeness::Complete, Completeness::Partial, Completeness::Unavailable, Completeness::Partial] as $expected) {
        $result = $source->fetchPart(EisContractManifest::detailRequest(), 'documents', ContractRuntime::context());
        Assert::assertInstanceOf(DetailFetched::class, $result);
        expect($result->snapshot->parts[0]->completeness)->toBe($expected);
        if ($expected === Completeness::Complete) {
            expect(array_column($result->snapshot->documents, 'externalId'))->toBe(array_map(
                static fn (int $id): string => sprintf('%032X', $id), range(1, 6),
            ));
        } else {
            expect($result->snapshot->complete())->toBeFalse();
        }
    }
});

test('отмена извещения ЕИС сохраняет идентификатор карточки', function (): void {
    $cancelled = str_replace('Подача заявок', 'Определение поставщика отменено', eisReplayBody('card-44fz.html'));
    $source = EisContractManifest::detail(EisDetailFixtures::outbound([eisReplayBody('card-44fz.html'), $cancelled]));
    $request = EisDetailFixtures::request();
    foreach (['Подача заявок', 'Определение поставщика отменено'] as $stage) {
        $result = $source->fetchPart($request, 'common-info', ContractRuntime::context());
        Assert::assertInstanceOf(DetailFetched::class, $result);
        expect($result->snapshot->identity)->toEqual($request->identity)
            ->and($result->snapshot->sourceStage)->toBe($stage);
    }
});
