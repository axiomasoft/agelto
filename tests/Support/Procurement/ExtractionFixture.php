<?php

declare(strict_types=1);

namespace Tests\Support\Procurement;

use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use ControLlm\Application\Schema\CanonicalJson;
use PHPUnit\Framework\Assert;
use stdClass;
use Webmozart\Assert\Assert as Check;

/** @phpstan-import-type AttachedEstimate from AttachedEstimateContract */
final class ExtractionFixture
{
    /** A missing field must fail even when the expected value is null. */
    public static function field(mixed $value, string $path): mixed
    {
        return data_get($value, $path, static fn () => Assert::fail("Missing field {$path}"));
    }

    /** @return AttachedEstimate */
    public static function estimate(mixed $estimate): array
    {
        $raw = CanonicalJson::encode(['estimates' => [$estimate]]);

        return (new AttachedEstimateContract)->validateStructure($raw, AttachedEstimateContract::schema())['estimates'][0];
    }

    /** @param  array<string, mixed>|null  $receipt */
    public static function requestBody(?array $receipt): stdClass
    {
        $encoded = Check::string($receipt['body_base64'] ?? null);

        return CanonicalJson::decodeObject(Check::string(base64_decode($encoded, true)));
    }
}
