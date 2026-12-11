<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Process\Inputs;

/**
 * Work input pinned to the subject head generation that was current when its intent was admitted.
 * A pending intent that is activated later re-pins such works to the current head, so the generic
 * intent queue never needs to know which stage carries the pin.
 */
interface HeadPinnedInput extends WorkInput
{
    public function pinnedHeadGeneration(): int;

    public function repinnedTo(int $headGeneration): static;
}
