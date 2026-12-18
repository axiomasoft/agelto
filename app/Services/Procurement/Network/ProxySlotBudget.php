<?php

declare(strict_types=1);

namespace App\Services\Procurement\Network;

/** Профили и HTTP/AI имеют разные ограничения, но могут делить физический выход. */
final class ProxySlotBudget
{
    private int $free;

    private int $browserFree;

    private int $busyProfiles = 0;

    public function __construct(int $capacity, private readonly ?BrowserProfileCapacity $profiles)
    {
        $this->free = $capacity;
        // При одном слоте решает только возраст. Длинные pending не могут занять резерв HTTP/AI.
        $this->browserFree = $capacity - min(2, intdiv($capacity, 4));
    }

    public function full(): bool
    {
        return $this->free <= 0;
    }

    public function held(?string $browserRoute): void
    {
        $this->free--;
        if ($browserRoute !== null) {
            $this->browserFree--;
            if ($this->profiles !== null && in_array($browserRoute, $this->profiles->poolKeys, true)) {
                $this->busyProfiles++;
            }
        }
    }

    /** Вызывается в порядке aging. Пропущенный кандидат не расходует место другого класса. */
    public function take(bool $browser): bool
    {
        if ($this->full()) {
            return false;
        }
        if ($browser) {
            if ($this->browserFree <= 0 || ($this->profiles !== null && $this->busyProfiles >= $this->profiles->profiles)) {
                return false;
            }
            $this->browserFree--;
            $this->busyProfiles++;
        }
        $this->free--;

        return true;
    }
}
