<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document\Retention;

use App\Enums\Procurement\Document\RetentionMode;
use Illuminate\Support\Facades\Cache;

/** Позиция обхода помогает дойти до конца очереди. Решение об удалении всегда проверяет БД. */
final readonly class RetentionCursor
{
    private function __construct(private string $key) {}

    public static function originals(string $platform, RetentionMode $mode): self
    {
        return new self('documents.retention.cursor.'.$platform.'.'.$mode->value);
    }

    public static function representations(int $days): self
    {
        return self::scoped('documents.retention.representations.cursor.'.$days);
    }

    public static function evictedRepresentations(): self
    {
        return self::scoped('documents.retention.evicted_representations.cursor');
    }

    private static function scoped(string $key): self
    {
        return new self(config('documents.retention.platforms') === null ? $key : $key.'.'.RetentionPlatforms::configured()->cursorKey());
    }

    public function position(): int
    {
        // Redis может вернуть целое число строкой.
        $id = filter_var(Cache::get($this->key), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($id) ? $id : 0;
    }

    public function advance(int $lastExamined): void
    {
        Cache::put($this->key, $lastExamined, now()->addDay());
    }
}
