<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Operator;

use App\Services\Procurement\Discovery\Execution\Admission;
use App\Services\Procurement\Discovery\Repositories\CallRepository;
use App\Services\Procurement\Discovery\Text;
use DomainException;
use Illuminate\Support\Str;

final readonly class AbandonCall
{
    public function __construct(private Admission $admission, private CallRepository $calls) {}

    /** Explicit operator decision after checking the provider. Never impersonate the original owner. */
    public function apply(string $run, string $key, string $reason, bool $confirmedNotFound = false): void
    {
        $actor = Access::actor('decide');
        $this->admission->check();
        $reason = Text::mask(Text::spaces($reason));
        if (! Str::isUuid($run) || ! preg_match('/^[a-f0-9]{64}$/D', $key) || $reason === '' || mb_strlen($reason) > 500) {
            throw new DomainException('invalid_resolution');
        }
        $this->calls->abandon($run, $key, $actor, $reason, $confirmedNotFound);
    }
}
