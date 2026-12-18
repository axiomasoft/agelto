<?php

declare(strict_types=1);

namespace App\Services\Ops\Delivery;

use App\Dto\Procurement\Network\Http\HttpRequestPayload;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Services\Ops\Data\DeliveryState;
use App\Services\Ops\Data\LeaseBudget;
use App\Services\Procurement\Proxyma\Caller\TelegramOutbound;
use Illuminate\Support\Facades\Http;
use Throwable;

final class OpsTelegramChannel
{
    public function send(DeliveryTarget $target, OpsIncidentNotification $notification): DeliveryResult
    {
        $token = config('services.telegram.bot_token');
        if (! is_string($token) || ! preg_match('/^[a-zA-Z0-9:_-]+$/D', $token)) {
            return new DeliveryResult(DeliveryState::Failed, 'telegram_configuration');
        }

        $path = "/bot{$token}/sendMessage";
        $payload = ['chat_id' => $target->routeNotificationFor('telegram'), 'text' => $notification->text(),
            'link_preview_options' => ['is_disabled' => true]];

        try {
            if (! $notification->critical) {
                $origin = config('services.telegram.api_url', 'https://api.telegram.org');
                if (! is_string($origin)) {
                    return new DeliveryResult(DeliveryState::Failed, 'telegram_configuration');
                }
                $accepted = app(TelegramOutbound::class)->send(new SafeUrl(rtrim($origin, '/').$path),
                    new HttpRequestPayload(['content-type' => 'application/json'], json_encode($payload, JSON_THROW_ON_ERROR)));

                return $accepted
                    ? new DeliveryResult(DeliveryState::Accepted, 'telegram_proxyma')
                    : new DeliveryResult(DeliveryState::Ambiguous, 'telegram_unconfirmed');
            }

            // Fixed destination, no redirects or environment proxy for emergency messages.
            $response = Http::withOptions(['proxy' => ''])->withoutRedirecting()->connectTimeout(3)->timeout(LeaseBudget::TELEGRAM_SECONDS)
                ->post('https://api.telegram.org'.$path, $payload);
            if ($response->successful() && $response->json('ok') === true) {
                return new DeliveryResult(DeliveryState::Accepted, 'telegram_direct');
            }
            $error = $response->json('error_code');
            $code = is_int($error) && $response->json('ok') === false ? $error : $response->status();
            if ($code === 429 || ($code >= 500 && $response->json('ok') === false)) {
                $retry = $response->json('parameters.retry_after');
                $header = $response->header('Retry-After');
                $seconds = ctype_digit($header) ? (int) $header : (strtotime($header) ?: 0) - time();

                return new DeliveryResult(DeliveryState::RetryWait, 'telegram_rejected', max(0, $seconds, is_int($retry) ? $retry : 0));
            }
            if ($code >= 400 && $code < 500 && $code !== 408) {
                return new DeliveryResult(DeliveryState::Failed, 'telegram_rejected');
            }
        } catch (Throwable) {
            // Never propagate bot URLs, payloads or uncertain writes to the retry loop.
        }

        return new DeliveryResult(DeliveryState::Ambiguous, 'telegram_unconfirmed');
    }
}
