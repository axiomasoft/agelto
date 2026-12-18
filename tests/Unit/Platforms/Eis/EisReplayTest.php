<?php

declare(strict_types=1);

use App\Dto\Platforms\Eis\EisListingCursor;
use App\Dto\Platforms\Eis\EisPolicy;
use App\Dto\Procurement\Acquisition\Detail\DetailFetched;
use App\Dto\Procurement\Acquisition\Detail\DetailRequest;
use App\Dto\Procurement\Acquisition\Fetch\FetchDeferred;
use App\Dto\Procurement\Acquisition\Listing\ListingFetched;
use App\Dto\Procurement\Acquisition\Listing\ListingRequest;
use App\Dto\Procurement\Network\Outcome\TransportSucceeded;
use App\Enums\Procurement\Network\NetworkDeferralReason;
use App\Enums\Procurement\Platform\AssessmentReason;
use App\Enums\Procurement\Platform\Completeness;
use App\Enums\Procurement\Platform\TerminalProof;
use App\Services\Platforms\Eis\Card\EisCardCatalog;
use App\Services\Platforms\Eis\Card\EisDetailParser;
use App\Services\Platforms\Eis\EisDetailSource;
use PHPUnit\Framework\Assert;
use Symfony\Component\DomCrawler\Crawler;
use Tests\Support\Platforms\Contract\ContractRuntime;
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

function eisReplayResponse(string $file): TransportSucceeded
{
    return new TransportSucceeded(ContractRuntime::response(eisReplayBody($file), str_ends_with($file, '.csv') ? 'text/csv' : 'text/html'));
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

test('ЕИС повторяет запрос листинга и карточки после временного ответа HTTP 200', function (string $file, NetworkDeferralReason $reason, int $seconds): void {
    $now = new DateTimeImmutable('2026-10-31T12:00:00Z');
    $context = ContractRuntime::context($now);
    $outbound = new RecordingOutbound([eisReplayResponse($file), eisReplayResponse($file)]);
    $listing = EisContractManifest::listing($outbound)->fetch(EisContractManifest::request(), $context);
    $detail = EisContractManifest::detail($outbound)->fetchPart(EisDetailFixtures::request(), 'common-info', $context);

    foreach ([$listing, $detail] as $result) {
        Assert::assertInstanceOf(FetchDeferred::class, $result);
        expect($result->reason)->toBe($reason)
            ->and($result->retryAt->value->getTimestamp())->toBe($now->getTimestamp() + $seconds);
    }
})->with([
    ['challenge.html', NetworkDeferralReason::RateLimit, 60],
    ['maintenance.html', NetworkDeferralReason::DependencyUnavailable, 60],
    ['empty.html', NetworkDeferralReason::DependencyUnavailable, 4],
]);
