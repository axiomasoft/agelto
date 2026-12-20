<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Membership;

use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Неизменяемое событие изменения состава корневых документов пакета (D05 / S11 §3).
 */
final readonly class MembershipEvent
{
    public string $epochMonth;

    public DateTimeImmutable $observedAt;

    public function __construct(
        string|DateTimeInterface $epochMonth,
        public SubjectKindCode $subjectKind,
        public int $subjectId,
        public int $documentId,
        public MembershipEventKind $eventKind,
        DateTimeInterface $observedAt,
        public ?int $documentVersionId = null,
        public ?string $contentHash = null,
        public ?string $sourceRevisionRef = null,
        public ?int $tenantId = null,
    ) {
        if ($subjectId <= 0) {
            throw new InvalidArgumentException('subjectId must be positive.');
        }
        if ($documentId <= 0) {
            throw new InvalidArgumentException('documentId must be positive.');
        }
        if ($documentVersionId !== null && $documentVersionId <= 0) {
            throw new InvalidArgumentException('documentVersionId must be positive when provided.');
        }
        if ($contentHash !== null && preg_match('/^[0-9a-f]{64}$/D', $contentHash) !== 1) {
            throw new InvalidArgumentException('contentHash must be a canonical 64-char lowercase SHA-256 hex digest.');
        }

        $this->epochMonth = self::normalizeEpochMonth($epochMonth);
        $this->observedAt = CarbonImmutable::instance($observedAt)->utc()->toDateTimeImmutable();
    }

    public static function epochMonthFromTimestamp(DateTimeInterface $timestamp): string
    {
        return CarbonImmutable::instance($timestamp)->utc()->startOfMonth()->format('Y-m-d');
    }

    private static function normalizeEpochMonth(string|DateTimeInterface $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return self::epochMonthFromTimestamp($value);
        }
        if (preg_match('/^\d{4}-\d{2}-01$/D', $value) !== 1) {
            throw new InvalidArgumentException("epochMonth must be YYYY-MM-01, got '{$value}'.");
        }

        return $value;
    }
}
