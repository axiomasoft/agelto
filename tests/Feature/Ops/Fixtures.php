<?php

declare(strict_types=1);

use App\Models\Ops\Recipient;
use App\Models\Ops\Subscription;
use App\Services\Ops\Checks\Rules;
use App\Services\Ops\CheckSlots;
use App\Services\Ops\Data\Channel;
use App\Services\Ops\Data\Checker;
use App\Services\Ops\Data\Policy;
use App\Services\Ops\Data\Slot;
use Carbon\CarbonImmutable;

function opsRecipient(Channel $channel, string $environment = 'testing'): Recipient
{
    $recipient = Recipient::query()->forceCreate([
        'environment' => $environment, 'channel' => $channel, 'verified_at' => now(),
        'address' => $channel === Channel::Mail ? 'ops@example.test' : '1234', 'mask' => '***',
    ]);
    foreach (['primary', 'secondary'] as $group) {
        foreach (['opened', 'escalated', 'resolved'] as $phase) {
            Subscription::query()->forceCreate([
                'recipient_id' => $recipient->id, 'group_key' => $group, 'rule_id' => 'T03',
                'severity' => 'critical', 'event_type' => $phase,
            ]);
        }
    }

    return $recipient;
}

function opsClaim(CarbonImmutable $at, Policy $policy, Checker $checker = Checker::Disk): Slot
{
    return app(CheckSlots::class)->claim('testing', $checker, $at, $policy)
        ?? throw new LogicException('Expected an available slot');
}

function opsDiskTick(CarbonImmutable $at, int|false $free, Policy $policy): void
{
    $slot = opsClaim($at, $policy);
    $result = (new Rules($at, $policy))->disk(100, $free);
    expect(app(CheckSlots::class)->complete($slot, [$result], 1))->toBeTrue();
}
