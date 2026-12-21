<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Extraction;

use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Intelligence\Contract\NullReason;
use App\Enums\Procurement\Intelligence\Storage\SectionRoleCode;
use App\Enums\Procurement\Intelligence\Storage\SectionStatusCode;
use App\Enums\Procurement\Intelligence\Storage\SourceChannelCode;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Services\Procurement\Process\Infrastructure\PayloadReader;
use ControLlm\Application\Schema\CanonicalJson;

/**
 * Единый мульти-секционный контейнер результата не-оконного извлечения (`document-extraction/1`, D04 Вариант B).
 */
final readonly class DocumentExtractionEnvelope implements ValidatedStageResult
{
    public const string SCHEMA_VERSION = 'document-extraction/1';

    /** @var list<string> */
    private const array REQUIRED_SECTION_KEYS = [
        'role',
        'fragment_span',
        'schema',
        'status',
        'null_reason',
        'payload',
    ];

    /** @var list<string> */
    private const array OPTIONAL_SECTION_KEYS = [
        'prompt_version',
        'span_hash',
        'estimate_id',
        'source_channel',
        'claims_count',
        'issues_count',
    ];

    /** @var list<array<string, mixed>> */
    public array $sections;

    /** @var array<string, mixed> */
    public array $coverage;

    /**
     * @param  array<array-key, array<array-key, mixed>>  $sections
     * @param  array<array-key, mixed>  $coverage
     */
    public function __construct(
        array $sections,
        array $coverage = [],
        public ?string $sourceObservedAt = null,
        public string $schema = self::SCHEMA_VERSION,
    ) {
        if ($schema !== self::SCHEMA_VERSION) {
            throw new \InvalidArgumentException('Unsupported document extraction envelope schema.');
        }
        if (! array_is_list($sections)) {
            throw new \InvalidArgumentException('Document extraction envelope sections must be a list.');
        }
        if ($coverage !== [] && array_is_list($coverage)) {
            throw new \InvalidArgumentException('Document extraction envelope coverage must be an associative map.');
        }
        if ($sourceObservedAt !== null && ! self::isValidTimestamp($sourceObservedAt)) {
            throw new \InvalidArgumentException('Document extraction envelope sourceObservedAt must be an ISO-8601 UTC/offset timestamp.');
        }

        $normalizedSections = [];
        foreach ($sections as $section) {
            $normalizedSections[] = self::validateSection($section);
        }

        $this->sections = $normalizedSections;
        $this->coverage = self::ensureStringKeys($coverage, 'coverage');
    }

    public function stage(): StageCode
    {
        return StageCode::Extraction;
    }

    /** @return array{schema: string, sections: list<array<string, mixed>>, coverage: array<string, mixed>, source_observed_at: ?string} */
    public function toArray(): array
    {
        return [
            'schema' => $this->schema,
            'sections' => $this->sections,
            'coverage' => $this->coverage,
            'source_observed_at' => $this->sourceObservedAt,
        ];
    }

    public function toJson(): string
    {
        $sections = array_map(static function (array $section): array {
            $encoded = $section;
            $fragmentSpan = $section['fragment_span'] ?? [];
            $encoded['fragment_span'] = $fragmentSpan === [] ? (object) [] : $fragmentSpan;
            $payload = $section['payload'] ?? null;
            if (is_array($payload) && $payload === []) {
                $encoded['payload'] = (object) [];
            }

            return $encoded;
        }, $this->sections);

        return CanonicalJson::encode([
            'schema' => $this->schema,
            'sections' => $sections,
            'coverage' => $this->coverage === [] ? (object) [] : $this->coverage,
            'source_observed_at' => $this->sourceObservedAt,
        ]);
    }

    public function sha256(): ContentHash
    {
        return ContentHash::of($this->toJson());
    }

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data): self
    {
        $expectedKeys = ['schema', 'sections', 'coverage', 'source_observed_at'];
        $actualKeys = array_keys($data);
        sort($actualKeys);
        sort($expectedKeys);
        if ($actualKeys !== $expectedKeys) {
            throw new \InvalidArgumentException('Document extraction envelope fields do not match its closed schema.');
        }

        $schema = $data['schema'] ?? null;
        $sections = $data['sections'] ?? null;
        $coverage = $data['coverage'] ?? null;
        $sourceObservedAt = $data['source_observed_at'] ?? null;

        if (! is_string($schema)) {
            throw new \InvalidArgumentException('Document extraction envelope schema must be a string.');
        }
        if (! is_array($sections) || ! array_is_list($sections)) {
            throw new \InvalidArgumentException('Document extraction envelope sections must be a list.');
        }
        if (! is_array($coverage) || ($coverage !== [] && array_is_list($coverage))) {
            throw new \InvalidArgumentException('Document extraction envelope coverage must be an object.');
        }
        if ($sourceObservedAt !== null && ! is_string($sourceObservedAt)) {
            throw new \InvalidArgumentException('Document extraction envelope source_observed_at must be a string or null.');
        }

        /** @var list<array<string, mixed>> $typedSections */
        $typedSections = [];
        foreach ($sections as $entry) {
            if (! is_array($entry) || ($entry !== [] && array_is_list($entry))) {
                throw new \InvalidArgumentException('Each document extraction section must be an object.');
            }
            $typedSections[] = self::ensureStringKeys($entry, 'section');
        }

        return new self(
            sections: $typedSections,
            coverage: self::ensureStringKeys($coverage, 'coverage'),
            sourceObservedAt: $sourceObservedAt,
            schema: $schema,
        );
    }

    public static function fromJson(string $json): self
    {
        $reader = PayloadReader::json($json);
        $reader->keys(['schema', 'sections', 'coverage', 'source_observed_at']);

        $schema = $reader->string('schema');
        $rawSections = $reader->list('sections');
        $coverageObject = $reader->object('coverage');
        $sourceObservedAt = $reader->isNull('source_observed_at') ? null : $reader->string('source_observed_at');

        $sections = [];
        foreach ($rawSections as $rawSection) {
            if (! $rawSection instanceof \stdClass) {
                throw new \InvalidArgumentException('Each document extraction section must be a JSON object.');
            }
            $sectionReader = new PayloadReader($rawSection);
            $sectionReader->object('fragment_span');
            if (! $sectionReader->isNull('payload')) {
                $sectionReader->object('payload');
            }
            $sections[] = CanonicalJson::decodeAssocObject(CanonicalJson::encode($rawSection));
        }

        return new self(
            sections: $sections,
            coverage: CanonicalJson::decodeAssocObject(CanonicalJson::encode($coverageObject->object)),
            sourceObservedAt: $sourceObservedAt,
            schema: $schema,
        );
    }

    /**
     * @param  array<array-key, mixed>  $section
     * @return array<string, mixed>
     */
    private static function validateSection(array $section): array
    {
        if ($section === [] || array_is_list($section)) {
            throw new \InvalidArgumentException('Each document extraction section must be a non-empty associative array.');
        }

        $section = self::ensureStringKeys($section, 'section');
        $allowedKeys = [...self::REQUIRED_SECTION_KEYS, ...self::OPTIONAL_SECTION_KEYS];
        foreach (self::REQUIRED_SECTION_KEYS as $requiredKey) {
            if (! array_key_exists($requiredKey, $section)) {
                throw new \InvalidArgumentException("Document extraction section is missing required field: {$requiredKey}.");
            }
        }
        foreach (array_keys($section) as $key) {
            if (! in_array($key, $allowedKeys, true)) {
                throw new \InvalidArgumentException("Document extraction section has unrecognized field: {$key}.");
            }
        }

        if (! is_string($section['role'])) {
            throw new \InvalidArgumentException('Document extraction section role must be a string.');
        }
        SectionRoleCode::fromKey($section['role']);

        if (! is_array($section['fragment_span']) || ($section['fragment_span'] !== [] && array_is_list($section['fragment_span']))) {
            throw new \InvalidArgumentException('Document extraction section fragment_span must be an associative map.');
        }

        if (! is_string($section['schema']) || trim($section['schema']) === '') {
            throw new \InvalidArgumentException('Document extraction section schema must be a non-empty string.');
        }

        if (! is_string($section['status'])) {
            throw new \InvalidArgumentException('Document extraction section status must be a string.');
        }
        SectionStatusCode::fromKey($section['status']);

        if ($section['null_reason'] !== null) {
            if (! is_string($section['null_reason']) || NullReason::tryFrom($section['null_reason']) === null) {
                throw new \InvalidArgumentException('Document extraction section null_reason must be null or a valid NullReason value.');
            }
        }

        if ($section['payload'] !== null && (! is_array($section['payload']) || ($section['payload'] !== [] && array_is_list($section['payload'])))) {
            throw new \InvalidArgumentException('Document extraction section payload must be null or an associative map.');
        }

        if (array_key_exists('prompt_version', $section) && (! is_string($section['prompt_version']) || trim($section['prompt_version']) === '')) {
            throw new \InvalidArgumentException('Document extraction section prompt_version must be a non-empty string.');
        }

        if (array_key_exists('span_hash', $section)) {
            if (! is_string($section['span_hash'])) {
                throw new \InvalidArgumentException('Document extraction section span_hash must be a SHA-256 hex string.');
            }
            new ContentHash($section['span_hash']);
        }

        if (array_key_exists('estimate_id', $section) && $section['estimate_id'] !== null && (! is_int($section['estimate_id']) || $section['estimate_id'] <= 0)) {
            throw new \InvalidArgumentException('Document extraction section estimate_id must be a positive integer or null.');
        }

        if (array_key_exists('source_channel', $section) && $section['source_channel'] !== null) {
            if (! is_string($section['source_channel'])) {
                throw new \InvalidArgumentException('Document extraction section source_channel must be a string or null.');
            }
            SourceChannelCode::fromKey($section['source_channel']);
        }

        if (array_key_exists('claims_count', $section) && (! is_int($section['claims_count']) || $section['claims_count'] < 0)) {
            throw new \InvalidArgumentException('Document extraction section claims_count must be a non-negative integer.');
        }

        if (array_key_exists('issues_count', $section) && (! is_int($section['issues_count']) || $section['issues_count'] < 0)) {
            throw new \InvalidArgumentException('Document extraction section issues_count must be a non-negative integer.');
        }

        return $section;
    }

    /**
     * @param  array<array-key, mixed>  $map
     * @return array<string, mixed>
     */
    private static function ensureStringKeys(array $map, string $label): array
    {
        $typed = [];
        foreach ($map as $key => $value) {
            if (! is_string($key)) {
                throw new \InvalidArgumentException("Document extraction {$label} keys must be strings.");
            }
            $typed[$key] = $value;
        }

        return $typed;
    }

    private static function isValidTimestamp(string $value): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $value) !== 1) {
            return false;
        }

        try {
            new \DateTimeImmutable($value);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
