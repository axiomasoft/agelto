<?php

declare(strict_types=1);

namespace App\Services\Ops\Delivery;

use App\Models\Ops\Event;
use App\Services\Ops\Data\Channel;
use App\Services\Ops\Data\DeliveryState;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

final class SendOpsNotification
{
    public function send(Event $event, Channel $channel, string $address): DeliveryResult
    {
        if (trim($address) === '' || ($channel === Channel::Mail && ! filter_var($address, FILTER_VALIDATE_EMAIL))) {
            return new DeliveryResult(DeliveryState::Failed, 'invalid_address');
        }
        if ($channel === Channel::Mail && ! $this->mailConfigured()) {
            return new DeliveryResult(DeliveryState::Failed, 'mail_configuration');
        }

        $target = new DeliveryTarget;
        $target->route($channel->value, $address);
        $notification = new OpsIncidentNotification($event, $channel);
        try {
            Notification::sendNow($target, $notification);
        } catch (Throwable $failure) {
            // Only a definite SMTP rejection is safe to repeat.
            if ($failure instanceof TransportExceptionInterface && $channel === Channel::Mail) {
                $code = $failure->getCode();
                if ($code >= 400 && $code < 500) {
                    return new DeliveryResult(DeliveryState::RetryWait, 'smtp_temporary');
                }
                if ($code >= 500 && $code < 600) {
                    return new DeliveryResult(DeliveryState::Failed, 'smtp_rejected');
                }
            }

            return $target->result ?? new DeliveryResult(DeliveryState::Ambiguous, 'transport_unconfirmed');
        }

        return $target->result ?? new DeliveryResult(DeliveryState::Cancelled, 'notification_skipped');
    }

    private function mailConfigured(): bool
    {
        $mailer = config('mail.default');
        $from = config('mail.from.address');
        if (! is_string($mailer) || ! is_string($from) || $from === 'hello@example.com'
            || ! filter_var($from, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $url = config("mail.mailers.{$mailer}.url");
        $transport = is_string($url) && $url !== ''
            ? parse_url($url, PHP_URL_SCHEME) : config("mail.mailers.{$mailer}.transport");

        return in_array($transport, ['smtp', 'smtps', 'ses', 'postmark', 'resend', 'sendmail'], true);
    }
}
