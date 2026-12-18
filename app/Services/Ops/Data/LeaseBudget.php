<?php

declare(strict_types=1);

namespace App\Services\Ops\Data;

use Illuminate\Support\Facades\Config;
use LogicException;

final class LeaseBudget
{
    public const int SUPERVISOR_SECONDS = 45;

    public const int STATEMENT_SECONDS = 2;

    public const int TELEGRAM_SECONDS = 10;

    public static function supervisor(): int
    {
        return self::checked('supervisor', self::SUPERVISOR_SECONDS + self::STATEMENT_SECONDS);
    }

    public static function delivery(): int
    {
        // TelegramOutbound owns a 60s standalone operation. Each delayed retry claims a new lease.
        $mailer = Config::string('mail.default');
        $timeout = config("mail.mailers.$mailer.timeout") ?? (int) ini_get('default_socket_timeout');
        if (! is_numeric($timeout) || $timeout <= 0) {
            throw new LogicException('Unbounded mail timeout.');
        }

        $mailBudget = Config::integer('ops.delivery.mail_transport_seconds');
        if ($mailBudget < ceil((float) $timeout)) {
            throw new LogicException('Mail timeout exceeds its transport budget.');
        }

        return self::checked('delivery', max(60, self::TELEGRAM_SECONDS, $mailBudget));
    }

    private static function checked(string $owner, int $transport): int
    {
        $lease = Config::integer("ops.$owner.lease_seconds");
        $commit = Config::integer("ops.$owner.commit_budget_seconds");
        $skew = Config::integer("ops.$owner.skew_margin_seconds");
        if ($commit <= 0 || $skew <= 0 || $lease < $transport + $commit + $skew) {
            throw new LogicException("Invalid Ops $owner lease budget.");
        }

        return $lease;
    }
}
