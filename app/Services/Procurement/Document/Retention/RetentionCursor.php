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
        return new self('documents.retention.representations.cursor.'.$days);
    }

    public static function evictedRepresentations(): self
    {
        return new self('documents.retention.evicted_representations.cursor');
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
