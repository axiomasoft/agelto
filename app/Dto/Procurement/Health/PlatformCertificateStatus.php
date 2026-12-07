<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Health;

use DateTimeImmutable;

final readonly class PlatformCertificateStatus
{
    public function __construct(
        public string $host,
        public string $fingerprintSha256,
        public string $subjectCn,
        public string $issuerCn,
        public DateTimeImmutable $validFrom,
        public DateTimeImmutable $validTo,
        public int $daysRemaining,
        public string $keyAlgorithm,
        public bool $expiringSoon,
        public bool $critical,
        public bool $expired,
        public string $serialNumber = '',
    ) {}
}
