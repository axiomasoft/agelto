<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Extraction;

use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Intelligence\Storage\PayloadStorageCode;
use App\Enums\Procurement\Intelligence\Storage\PiiStateCode;
use App\Enums\Procurement\Intelligence\Storage\SectionRoleCode;
use App\Enums\Procurement\Intelligence\Storage\SectionStatusCode;
use ControLlm\Application\Schema\CanonicalJson;
use InvalidArgumentException;

/**
 * Компактная квитанция-указатель (`intel-pointer/1`, строго < 1 КБ) в `agelto.prc_ai_analyses.result`,
 * ссылающаяся на активный синтез документа во внешней БД `agelto_intel` (S11 §4, D03).
 *
 * @phpstan-type SectionSummaryEntry array{role: string, schema: string, status: string, claims_count: int, issues_count: int}
 */
final readonly class IntelPointerProjection
{
    public const string SCHEMA = 'intel-pointer/1';

    public const int MAX_JSON_BYTES = 1024;

    /** @var list<string> */
    private const array REQUIRED_KEYS = [
        'schema',
        'synthesis_id',
        'epoch_month',
        'document_type',
        'schema_version',
        'sections_summary',
        'payload_sha256',
    ];

    /** @var list<string> */
    private const array OPTIONAL_KEYS = [
        'payload_storage',
        'payload_ref',
        'pii_state',
    ];

    /** @var list<SectionSummaryEntry> */
    public array $sectionsSummary;

    /**
     * @param  list<array<array-key, mixed>>  $sectionsSummary
     */
    public function __construct(
        public ProcessUuid $synthesisId,
        public string $epochMonth,
        public AiDocumentType $documentType,
        public string $schemaVersion,
        array $sectionsSummary,
        public ContentHash $payloadSha256,
        public PayloadStorageCode $payloadStorage = PayloadStorageCode::Inline,
        public ?string $payloadRef = null,
        public PiiStateCode $piiState = PiiStateCode::Clean,
        public string $schema = self::SCHEMA,
    ) {
        if ($schema !== self::SCHEMA) {
            throw new InvalidArgumentException('Unsupported intel pointer projection schema.');
        }
        if (! self::isValidEpochMonth($epochMonth)) {
            throw new InvalidArgumentException('Intel pointer epoch_month must be a valid first day of month (YYYY-MM-01).');
        }
        if ($documentType === AiDocumentType::Estimate || $documentType === AiDocumentType::Unknown) {
            throw new InvalidArgumentException('Intel pointer projection requires a non-estimate known AiDocumentType.');
        }
        if (trim($schemaVersion) === '') {
            throw new InvalidArgumentException('Intel pointer schema_version must be a non-empty string.');
        }
        if (! $piiState->isPublishable()) {
            throw new InvalidArgumentException('Intel pointer pii_state must be clean or redacted.');
        }
        if ($payloadStorage === PayloadStorageCode::S3 && ($payloadRef === null || trim($payloadRef) === '')) {
            throw new InvalidArgumentException('Intel pointer with S3 storage requires a non-empty payload_ref.');
        }
        if ($payloadStorage === PayloadStorageCode::Inline && $payloadRef !== null) {
            throw new InvalidArgumentException('Intel pointer with inline storage must have null payload_ref.');
        }

        $normalizedSummary = [];
        foreach ($sectionsSummary as $entry) {
            $normalizedSummary[] = self::validateSectionSummary($entry);
        }
        $this->sectionsSummary = $normalizedSummary;

        if (strlen($this->toJson()) >= self::MAX_JSON_BYTES) {
            throw new InvalidArgumentException(sprintf(
                'Intel pointer projection exceeds %d-byte limit (%d bytes).',
                self::MAX_JSON_BYTES,
                strlen($this->toJson()),
            ));
        }
    }

    /**
     * Создаёт компактный указатель, при необходимости агрегируя/сокращая `sections_summary`
     * так, чтобы итоговый JSON гарантированно оставался строго < 1 КБ.
     *
     * @param  list<array<array-key, mixed>>  $sectionsSummary
     */
    public static function fromSynthesis(
        ProcessUuid $synthesisId,
        string $epochMonth,
        AiDocumentType $documentType,
        string $schemaVersion,
        array $sectionsSummary,
        ContentHash $payloadSha256,
        PayloadStorageCode $payloadStorage = PayloadStorageCode::Inline,
        ?string $payloadRef = null,
        PiiStateCode $piiState = PiiStateCode::Clean,
    ): self {
        $normalized = array_map(self::validateSectionSummary(...), $sectionsSummary);
        $candidate = self::encodeCandidate(
            $synthesisId, $epochMonth, $documentType, $schemaVersion, $normalized,
            $payloadSha256, $payloadStorage, $payloadRef, $piiState,
        );

        if (strlen($candidate) >= self::MAX_JSON_BYTES) {
            $normalized = self::compactSummary($normalized);
            while ($normalized !== [] && strlen(self::encodeCandidate(
                $synthesisId, $epochMonth, $documentType, $schemaVersion, $normalized,
                $payloadSha256, $payloadStorage, $payloadRef, $piiState,
            )) >= self::MAX_JSON_BYTES) {
                array_pop($normalized);
            }
        }

        return new self(
            synthesisId: $synthesisId,
            epochMonth: $epochMonth,
            documentType: $documentType,
            schemaVersion: $schemaVersion,
            sectionsSummary: $normalized,
            payloadSha256: $payloadSha256,
            payloadStorage: $payloadStorage,
            payloadRef: $payloadRef,
            piiState: $piiState,
        );
    }

    /**
     * @return array{
     *     schema: string,
     *     synthesis_id: string,
     *     epoch_month: string,
     *     document_type: string,
     *     schema_version: string,
     *     sections_summary: list<SectionSummaryEntry>,
     *     payload_sha256: string,
     *     payload_storage: string,
     *     payload_ref: ?string,
     *     pii_state: string
     * }
     */
    public function toArray(): array
    {
        return [
            'schema' => $this->schema,
            'synthesis_id' => $this->synthesisId->value,
            'epoch_month' => $this->epochMonth,
            'document_type' => $this->documentType->value,
            'schema_version' => $this->schemaVersion,
            'sections_summary' => $this->sectionsSummary,
            'payload_sha256' => $this->payloadSha256->hex,
            'payload_storage' => $this->payloadStorage->key(),
            'payload_ref' => $this->payloadRef,
            'pii_state' => $this->piiState->key(),
        ];
    }

    public function toJson(): string
    {
        return CanonicalJson::encode($this->toArray());
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $allowedKeys = [...self::REQUIRED_KEYS, ...self::OPTIONAL_KEYS];
        foreach (self::REQUIRED_KEYS as $required) {
            if (! array_key_exists($required, $data)) {
                throw new InvalidArgumentException("Intel pointer projection is missing required field: {$required}.");
            }
        }
        foreach (array_keys($data) as $key) {
            if (! is_string($key) || ! in_array($key, $allowedKeys, true)) {
                throw new InvalidArgumentException('Intel pointer projection contains unrecognized field.');
            }
        }

        $schema = $data['schema'];
        $synthesisId = $data['synthesis_id'];
        $epochMonth = $data['epoch_month'];
        $documentTypeRaw = $data['document_type'];
        $schemaVersion = $data['schema_version'];
        $sectionsSummary = $data['sections_summary'];
        $payloadSha256 = $data['payload_sha256'];

        if (! is_string($schema) || ! is_string($synthesisId) || ! is_string($epochMonth)
            || ! is_string($documentTypeRaw) || ! is_string($schemaVersion) || ! is_string($payloadSha256)) {
            throw new InvalidArgumentException('Intel pointer projection scalar fields must be strings.');
        }
        if (! is_array($sectionsSummary) || ! array_is_list($sectionsSummary)) {
            throw new InvalidArgumentException('Intel pointer projection sections_summary must be a list.');
        }

        $documentType = AiDocumentType::tryFrom($documentTypeRaw);
        if ($documentType === null) {
            throw new InvalidArgumentException("Unknown AiDocumentType in intel pointer projection: {$documentTypeRaw}.");
        }

        $payloadStorage = PayloadStorageCode::Inline;
        if (array_key_exists('payload_storage', $data)) {
            if (! is_string($data['payload_storage'])) {
                throw new InvalidArgumentException('Intel pointer payload_storage must be a string.');
            }
            $payloadStorage = PayloadStorageCode::fromKey($data['payload_storage']);
        }

        $payloadRef = null;
        if (array_key_exists('payload_ref', $data)) {
            if ($data['payload_ref'] !== null && ! is_string($data['payload_ref'])) {
                throw new InvalidArgumentException('Intel pointer payload_ref must be a string or null.');
            }
            $payloadRef = $data['payload_ref'];
        }

        $piiState = PiiStateCode::Clean;
        if (array_key_exists('pii_state', $data)) {
            if (! is_string($data['pii_state'])) {
                throw new InvalidArgumentException('Intel pointer pii_state must be a string.');
            }
            $piiState = PiiStateCode::fromKey($data['pii_state']);
        }

        /** @var list<array<array-key, mixed>> $typedSummary */
        $typedSummary = [];
        foreach ($sectionsSummary as $entry) {
            if (! is_array($entry)) {
                throw new InvalidArgumentException('Each intel pointer sections_summary entry must be an object.');
            }
            $typedSummary[] = $entry;
        }

        return new self(
            synthesisId: new ProcessUuid($synthesisId),
            epochMonth: $epochMonth,
            documentType: $documentType,
            schemaVersion: $schemaVersion,
            sectionsSummary: $typedSummary,
            payloadSha256: new ContentHash($payloadSha256),
            payloadStorage: $payloadStorage,
            payloadRef: $payloadRef,
            piiState: $piiState,
            schema: $schema,
        );
    }

    public static function fromJson(string $json): self
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new InvalidArgumentException('Invalid JSON in intel pointer projection.', previous: $error);
        }

        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new InvalidArgumentException('Intel pointer projection JSON must decode to an object.');
        }

        return self::fromArray($decoded);
    }

    /**
     * @param  array<array-key, mixed>  $entry
     * @return SectionSummaryEntry
     */
    private static function validateSectionSummary(array $entry): array
    {
        $expectedKeys = ['role', 'schema', 'status', 'claims_count', 'issues_count'];
        $actualKeys = array_keys($entry);
        sort($actualKeys);
        $sortedExpected = $expectedKeys;
        sort($sortedExpected);
        if ($actualKeys !== $sortedExpected) {
            throw new InvalidArgumentException('Intel pointer section summary entry does not match closed schema.');
        }

        $role = $entry['role'];
        $schema = $entry['schema'];
        $status = $entry['status'];
        $claimsCount = $entry['claims_count'];
        $issuesCount = $entry['issues_count'];

        if (! is_string($role) || ! is_string($schema) || trim($schema) === '' || ! is_string($status)) {
            throw new InvalidArgumentException('Intel pointer section summary role/schema/status must be non-empty strings.');
        }
        SectionRoleCode::fromKey($role);
        SectionStatusCode::fromKey($status);

        if (! is_int($claimsCount) || $claimsCount < 0 || ! is_int($issuesCount) || $issuesCount < 0) {
            throw new InvalidArgumentException('Intel pointer section summary counts must be non-negative integers.');
        }

        return [
            'role' => $role,
            'schema' => $schema,
            'status' => $status,
            'claims_count' => $claimsCount,
            'issues_count' => $issuesCount,
        ];
    }

    /**
     * @param  list<SectionSummaryEntry>  $entries
     * @return list<SectionSummaryEntry>
     */
    private static function compactSummary(array $entries): array
    {
        /** @var array<string, SectionSummaryEntry> $grouped */
        $grouped = [];
        foreach ($entries as $entry) {
            $key = $entry['role'].'|'.$entry['schema'].'|'.$entry['status'];
            if (! isset($grouped[$key])) {
                $grouped[$key] = $entry;
            } else {
                $grouped[$key] = [
                    'role' => $entry['role'],
                    'schema' => $entry['schema'],
                    'status' => $entry['status'],
                    'claims_count' => $grouped[$key]['claims_count'] + $entry['claims_count'],
                    'issues_count' => $grouped[$key]['issues_count'] + $entry['issues_count'],
                ];
            }
        }

        return array_values($grouped);
    }

    /**
     * @param  list<SectionSummaryEntry>  $sectionsSummary
     */
    private static function encodeCandidate(
        ProcessUuid $synthesisId,
        string $epochMonth,
        AiDocumentType $documentType,
        string $schemaVersion,
        array $sectionsSummary,
        ContentHash $payloadSha256,
        PayloadStorageCode $payloadStorage,
        ?string $payloadRef,
        PiiStateCode $piiState,
    ): string {
        return CanonicalJson::encode([
            'schema' => self::SCHEMA,
            'synthesis_id' => $synthesisId->value,
            'epoch_month' => $epochMonth,
            'document_type' => $documentType->value,
            'schema_version' => $schemaVersion,
            'sections_summary' => $sectionsSummary,
            'payload_sha256' => $payloadSha256->hex,
            'payload_storage' => $payloadStorage->key(),
            'payload_ref' => $payloadRef,
            'pii_state' => $piiState->key(),
        ]);
    }

    private static function isValidEpochMonth(string $value): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-01$/D', $value, $matches) !== 1) {
            return false;
        }

        return checkdate((int) $matches[2], 1, (int) $matches[1]);
    }
}
