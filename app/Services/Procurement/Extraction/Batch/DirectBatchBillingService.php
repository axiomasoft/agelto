<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Batch;

use App\Dto\Procurement\Ai\Batch\DirectBatchBillingSummary;
use App\Repositories\Procurement\Ai\Batch\DirectBatchBillingRepository;
use ControLlm\Application\Schema\CanonicalJson;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Сервис записи подтверждений провайдерского биллинга и раздельной сводки по аккаунту.
 */
final readonly class DirectBatchBillingService
{
    private const array ALLOWED_SOURCES = [
        'openai_costs_api',
        'billing_csv_export',
        'gemini_billing_export',
    ];

    public function __construct(
        private DirectBatchBillingRepository $repository = new DirectBatchBillingRepository,
    ) {}

    /**
     * Идемпотентно фиксирует подтверждённый расход из биллинга провайдера.
     *
     * @param  array<string, mixed>  $details
     */
    public function recordConfirmedSpend(
        string $source,
        string $provider,
        string $accountId,
        ?string $projectId,
        DateTimeInterface $periodStart,
        DateTimeInterface $periodEnd,
        string $currency,
        int $confirmedMicros,
        int $importVersion = 1,
        string $importFingerprint = '',
        array $details = [],
    ): string {
        if (! in_array($source, self::ALLOWED_SOURCES, true)) {
            throw new InvalidArgumentException("Unsupported billing confirmation source: {$source}.");
        }
        if ($provider === '' || $accountId === '') {
            throw new InvalidArgumentException('Billing confirmation requires non-empty provider and account_id.');
        }
        if ($projectId === '') {
            $projectId = null;
        }
        if ($periodEnd <= $periodStart) {
            throw new InvalidArgumentException('Billing confirmation period_end must be greater than period_start.');
        }
        if (preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            throw new InvalidArgumentException('Billing confirmation currency must be 3-letter ISO code.');
        }
        if ($confirmedMicros < 0 || $importVersion < 1) {
            throw new InvalidArgumentException('Invalid confirmed_micros or import_version.');
        }

        $fingerprint = $importFingerprint === ''
            ? CanonicalJson::hash([
                'source' => $source,
                'provider' => $provider,
                'account_id' => $accountId,
                'project_id' => $projectId,
                'period_start' => $periodStart->format('Y-m-d H:i:s.uP'),
                'period_end' => $periodEnd->format('Y-m-d H:i:s.uP'),
                'currency' => $currency,
                'confirmed_micros' => $confirmedMicros,
                'import_version' => $importVersion,
                'details' => $details,
            ])
            : strtolower($importFingerprint);

        if (preg_match('/^[0-9a-f]{64}$/D', $fingerprint) !== 1) {
            throw new InvalidArgumentException('Billing confirmation import_fingerprint must be SHA-256 hex.');
        }

        $detailsJson = $details === [] ? '{}' : CanonicalJson::encode($details);

        return $this->repository->insertConfirmationIdempotent(
            source: $source,
            provider: $provider,
            accountId: $accountId,
            projectId: $projectId,
            periodStart: $periodStart,
            periodEnd: $periodEnd,
            currency: $currency,
            confirmedMicros: $confirmedMicros,
            importVersion: $importVersion,
            importFingerprint: $fingerprint,
            detailsJson: $detailsJson,
        );
    }

    public function summarizeForAccount(
        string $provider,
        string $accountId,
        DateTimeInterface $from,
        DateTimeInterface $to,
        string $currency = 'USD',
        string $granularity = 'account_period',
    ): DirectBatchBillingSummary {
        if ($provider === '' || $accountId === '') {
            throw new InvalidArgumentException('Billing summary requires non-empty provider and account_id.');
        }
        if ($to <= $from) {
            throw new InvalidArgumentException('Billing summary interval end must be greater than start.');
        }
        if (preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            throw new InvalidArgumentException('Billing summary currency must be 3-letter ISO code.');
        }
        if ($granularity === '') {
            throw new InvalidArgumentException('Billing summary granularity must be non-empty.');
        }

        return $this->repository->summarizeForAccount(
            provider: $provider,
            accountId: $accountId,
            from: $from,
            to: $to,
            currency: $currency,
            granularity: $granularity,
        );
    }
}
