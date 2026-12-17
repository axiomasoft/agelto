<?php

declare(strict_types=1);

use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Exceptions\Procurement\Process\PublicationDeferred;
use App\Services\Procurement\Screening\ExtractionRoutePolicy;
use Carbon\CarbonImmutable;
use ControLlm\Domain\Dto\Routing\AllTargetsExhausted;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;

test('при отсутствии совместимой цели OCR завершает screening с явной причиной', function (bool $vision, ?string $reason): void {
    $request = new TargetSelectionRequest('estimate', TaskPurpose::Rows, requiresRawPdfVision: $vision, isScanned: true);
    $failure = $reason === null ? null : new AllTargetsExhausted(CarbonImmutable::now(), [
        'rejections' => $reason === '' ? [] : [['reason' => 'disabled'], ['reason' => $reason]],
    ]);

    expect(fn () => ExtractionRoutePolicy::check($request, $failure))
        ->toThrow(PublicationBlocked::class, BlockedReason::PdfExtractionRouteUnavailable->value);
})->with([
    'активен только провайдер без vision' => [true, 'missing_raw_pdf_vision'],
    'нет политик' => [true, ''],
    'нет каталога' => [true, null],
    'нет маршрута текстовых окон' => [false, 'context_window_exceeded'],
]);

test('временные ограничения и обычные документы сохраняют срок повтора', function (bool $scan, string $reason): void {
    $request = new TargetSelectionRequest('estimate', TaskPurpose::Rows, requiresRawPdfVision: $scan, isScanned: $scan);
    $retry = CarbonImmutable::now()->addMinutes(3);
    $failure = new AllTargetsExhausted($retry, [
        'rejections' => [['reason' => 'missing_raw_pdf_vision'], ['reason' => $reason]],
    ]);

    expect(fn () => ExtractionRoutePolicy::check($request, $failure))
        ->toThrow(function (PublicationDeferred $deferred) use ($retry): void {
            expect($deferred->reason)->toBe(DeferralReason::NoRoute)
                ->and($deferred->retryAt->value)->toEqual($retry);
        });
})->with([
    [true, 'target_cooldown'],
    [true, 'quota_exhausted'],
    [true, 'account_daily_budget_exceeded'],
    [false, 'disabled'],
]);
