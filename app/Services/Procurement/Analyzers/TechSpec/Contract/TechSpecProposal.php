<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Contract;

use InvalidArgumentException;

/**
 * Типизированное представление предложения `tech-spec-proposal/2` после структурной проверки (S03, 02.2b).
 */
final readonly class TechSpecProposal
{
    public const string SCHEMA_VERSION = 'tech-spec-proposal/2';

    /** @var list<string> */
    public const array SUPPORTED_VALUE_KINDS = [
        'quantity',
        'numeric_range',
    ];

    /** @var list<string> */
    public const array DEFERRED_VALUE_KINDS = [
        'categorical',
        'dimension_tuple',
        'schedule',
        'money_price',
        'regulatory',
    ];

    /**
     * @param  list<ProposalClaim>  $claims
     * @param  list<ProposalTag>  $tags
     * @param  list<ProposalReviewItem>  $review
     * @param  list<ProposalIssue>  $issues
     */
    public function __construct(
        public string $schema,
        public array $claims,
        public array $tags,
        public array $review,
        public array $issues,
    ) {}

    /**
     * Гидрация строго из `stdClass`, прошедшего `TechSpecProposalSchemaValidator`.
     */
    public static function fromDecodedObject(object $decoded): self
    {
        /** @var array<string, mixed> $vars */
        $vars = get_object_vars($decoded);

        $schema = self::requireString($vars, 'schema', '$.schema');
        $rawClaims = self::requireList($vars, 'claims', '$.claims');
        $rawTags = self::requireList($vars, 'tags', '$.tags');
        $rawReview = self::requireList($vars, 'review', '$.review');
        $rawIssues = self::requireList($vars, 'issues', '$.issues');

        $claims = [];
        foreach ($rawClaims as $index => $rawClaim) {
            if (! is_object($rawClaim)) {
                throw new InvalidArgumentException("Claim at \$.claims[{$index}] must be an object.");
            }
            $claims[] = self::hydrateClaim($rawClaim, "$.claims[{$index}]");
        }

        $tags = [];
        foreach ($rawTags as $index => $rawTag) {
            if (! is_object($rawTag)) {
                throw new InvalidArgumentException("Tag at \$.tags[{$index}] must be an object.");
            }
            /** @var array<string, mixed> $tagVars */
            $tagVars = get_object_vars($rawTag);
            $tags[] = new ProposalTag(
                axis: self::requireString($tagVars, 'axis', "$.tags[{$index}].axis"),
                label: self::requireString($tagVars, 'label', "$.tags[{$index}].label"),
                claimIds: self::requireStringList($tagVars, 'claim_ids', "$.tags[{$index}].claim_ids"),
            );
        }

        $review = [];
        foreach ($rawReview as $index => $rawReviewItem) {
            if (! is_object($rawReviewItem)) {
                throw new InvalidArgumentException("Review item at \$.review[{$index}] must be an object.");
            }
            /** @var array<string, mixed> $reviewVars */
            $reviewVars = get_object_vars($rawReviewItem);
            $review[] = new ProposalReviewItem(
                text: self::requireString($reviewVars, 'text', "$.review[{$index}].text"),
                claimIds: self::requireStringList($reviewVars, 'claim_ids', "$.review[{$index}].claim_ids"),
            );
        }

        $issues = [];
        foreach ($rawIssues as $index => $rawIssue) {
            if (! is_object($rawIssue)) {
                throw new InvalidArgumentException("Issue at \$.issues[{$index}] must be an object.");
            }
            /** @var array<string, mixed> $issueVars */
            $issueVars = get_object_vars($rawIssue);
            $issues[] = new ProposalIssue(
                reason: self::requireString($issueVars, 'reason', "$.issues[{$index}].reason"),
                fragmentId: self::requireString($issueVars, 'fragment_id', "$.issues[{$index}].fragment_id"),
            );
        }

        return new self(
            schema: $schema,
            claims: $claims,
            tags: $tags,
            review: $review,
            issues: $issues,
        );
    }

    /**
     * @return array{
     *     schema: string,
     *     claims: list<array<string, mixed>>,
     *     tags: list<array{axis: string, label: string, claim_ids: list<string>}>,
     *     review: list<array{text: string, claim_ids: list<string>}>,
     *     issues: list<array{reason: string, fragment_id: string}>
     * }
     */
    public function toArray(): array
    {
        return [
            'schema' => $this->schema,
            'claims' => array_map(static fn (ProposalClaim $claim): array => $claim->toArray(), $this->claims),
            'tags' => array_map(static fn (ProposalTag $tag): array => $tag->toArray(), $this->tags),
            'review' => array_map(static fn (ProposalReviewItem $item): array => $item->toArray(), $this->review),
            'issues' => array_map(static fn (ProposalIssue $issue): array => $issue->toArray(), $this->issues),
        ];
    }

    private static function hydrateClaim(object $rawClaim, string $path): ProposalClaim
    {
        /** @var array<string, mixed> $vars */
        $vars = get_object_vars($rawClaim);
        $id = self::requireString($vars, 'id', "{$path}.id");
        $valueKind = self::requireString($vars, 'value_kind', "{$path}.value_kind");
        $item = self::requireString($vars, 'item', "{$path}.item");
        $provenanceTier = self::requireString($vars, 'provenance_tier', "{$path}.provenance_tier");
        $nullReason = self::optionalString($vars, 'null_reason', "{$path}.null_reason");

        $rawEvidence = self::requireList($vars, 'evidence', "{$path}.evidence");
        $evidence = [];
        foreach ($rawEvidence as $evIndex => $evItem) {
            if (! is_object($evItem)) {
                throw new InvalidArgumentException("Evidence item at {$path}.evidence[{$evIndex}] must be an object.");
            }
            /** @var array<string, mixed> $evVars */
            $evVars = get_object_vars($evItem);
            $evidence[] = new ProposalEvidence(
                fragmentId: self::requireString($evVars, 'fragment_id', "{$path}.evidence[{$evIndex}].fragment_id"),
                quote: self::requireString($evVars, 'quote', "{$path}.evidence[{$evIndex}].quote"),
            );
        }

        if ($valueKind === 'quantity') {
            return new ProposalClaim(
                id: $id,
                valueKind: $valueKind,
                item: $item,
                provenanceTier: $provenanceTier,
                nullReason: $nullReason,
                evidence: $evidence,
                parentItem: self::optionalString($vars, 'parent_item', "{$path}.parent_item"),
                name: self::requireString($vars, 'name', "{$path}.name"),
                role: self::requireString($vars, 'role', "{$path}.role"),
                actor: self::requireString($vars, 'actor', "{$path}.actor"),
                quantity: self::requireString($vars, 'quantity', "{$path}.quantity"),
                unitRaw: self::requireString($vars, 'unit_raw', "{$path}.unit_raw"),
            );
        }

        if ($valueKind === 'numeric_range') {
            return new ProposalClaim(
                id: $id,
                valueKind: $valueKind,
                item: $item,
                provenanceTier: $provenanceTier,
                nullReason: $nullReason,
                evidence: $evidence,
                parameter: self::requireString($vars, 'parameter', "{$path}.parameter"),
                operator: self::requireString($vars, 'operator', "{$path}.operator"),
                value: self::requireString($vars, 'value', "{$path}.value"),
                valueMax: self::optionalString($vars, 'value_max', "{$path}.value_max"),
                unitRaw: self::requireString($vars, 'unit_raw', "{$path}.unit_raw"),
            );
        }

        return new ProposalClaim(
            id: $id,
            valueKind: $valueKind,
            item: $item,
            provenanceTier: $provenanceTier,
            nullReason: $nullReason,
            evidence: $evidence,
            raw: self::requireString($vars, 'raw', "{$path}.raw"),
        );
    }

    /**
     * @param  array<string, mixed>  $vars
     */
    private static function requireString(array $vars, string $key, string $path): string
    {
        $value = $vars[$key] ?? null;
        if (! is_string($value)) {
            throw new InvalidArgumentException("Expected string at {$path}.");
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $vars
     */
    private static function optionalString(array $vars, string $key, string $path): ?string
    {
        if (! array_key_exists($key, $vars) || $vars[$key] === null) {
            return null;
        }

        $value = $vars[$key];
        if (! is_string($value)) {
            throw new InvalidArgumentException("Expected string or null at {$path}.");
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $vars
     * @return list<mixed>
     */
    private static function requireList(array $vars, string $key, string $path): array
    {
        $value = $vars[$key] ?? null;
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException("Expected list at {$path}.");
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $vars
     * @return list<string>
     */
    private static function requireStringList(array $vars, string $key, string $path): array
    {
        $list = self::requireList($vars, $key, $path);
        $strings = [];
        foreach ($list as $index => $item) {
            if (! is_string($item)) {
                throw new InvalidArgumentException("Expected string at {$path}[{$index}].");
            }
            $strings[] = $item;
        }

        return $strings;
    }
}
