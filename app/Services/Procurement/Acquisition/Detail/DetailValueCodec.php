<?php

declare(strict_types=1);

namespace App\Services\Procurement\Acquisition\Detail;

use App\Dto\Organization\OrganizationIdentifierData;
use App\Dto\Procurement\Acquisition\Control\StatusProgress;
use App\Dto\Procurement\Acquisition\Control\StatusResult;
use App\Dto\Procurement\Acquisition\Detail\DetailProgress;
use App\Dto\Procurement\Acquisition\Detail\DetailRequest;
use App\Dto\Procurement\Acquisition\Detail\DetailResult;
use App\Dto\Procurement\Acquisition\Detail\ProcurementSnapshot;
use App\Dto\Procurement\Acquisition\Detail\SnapshotPart;
use App\Dto\Procurement\Acquisition\Listing\ListingFacts;
use App\Dto\Procurement\Details\AwardData;
use App\Dto\Procurement\Details\BidData;
use App\Dto\Procurement\Details\FinancingRowData;
use App\Dto\Procurement\Details\JournalEntryData;
use App\Dto\Procurement\Details\LotData;
use App\Dto\Procurement\Details\OrganizationData;
use App\Dto\Procurement\Details\PartyData;
use App\Dto\Procurement\Details\ProtocolData;
use App\Dto\Procurement\Details\PurchaseItemRowData;
use App\Dto\Procurement\Details\SupplierResultsData;
use App\Dto\Procurement\Document\Download\DocumentReference;
use App\Dto\Procurement\Document\Download\SourceDocumentKey;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Platform\Diagnostics\CursorEnvelope;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierType;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierValue;
use App\Dto\Procurement\Platform\Identity\SourceIdentity;
use App\Dto\Procurement\Process\Outcomes\ArtifactRef;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Organization\ProcurementPartyRole;
use App\Enums\Procurement\AwardStatus;
use App\Enums\Procurement\BidStatus;
use App\Enums\Procurement\Platform\Completeness;
use App\Enums\Procurement\Platform\SnapshotConsistency;
use Illuminate\Support\Carbon;

/** Closed JSON boundary. No unserialize, arbitrary class hydration or coercion. */
final readonly class DetailValueCodec
{
    private const array TYPES = [DetailProgress::class, DetailRequest::class, DetailResult::class,
        StatusProgress::class, StatusResult::class,
        ProcurementSnapshot::class, SnapshotPart::class, PartyData::class, OrganizationData::class,
        PurchaseItemRowData::class, FinancingRowData::class, JournalEntryData::class, LotData::class,
        SupplierResultsData::class,
        BidData::class, AwardData::class, ProtocolData::class, SourceIdentity::class, PlatformCode::class,
        SourceIdentifierType::class, SourceIdentifierValue::class, ArtifactRef::class, ContentHash::class,
        DocumentReference::class, SourceDocumentKey::class, OrganizationIdentifierData::class,
        ListingFacts::class];

    /** @var list<class-string> */
    private array $extensionTypes;

    /**
     * Trusted registry descriptors, never obtained from the payload.
     *
     * @param  class-string|array<array-key,class-string>|null  $extensionType
     */
    public function __construct(string|array|null $extensionType = null)
    {
        $types = is_string($extensionType) ? [$extensionType] : ($extensionType ?? []);
        if (! array_is_list($types) || count(array_unique($types)) !== count($types)) {
            throw new \InvalidArgumentException('Invalid extension descriptors.');
        }
        $this->extensionTypes = $types;
    }

    public function encode(object $value): string
    {
        $json = json_encode($this->pack($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        if (strlen($json) > 2097152) {
            throw new \InvalidArgumentException('Detail payload exceeds bound.');
        }

        return $json;
    }

    public function decode(string $json): object
    {
        if (strlen($json) > 2097152) {
            throw new \InvalidArgumentException('Detail payload exceeds bound.');
        }
        $value = $this->unpack(json_decode($json, true, 32, JSON_THROW_ON_ERROR));
        if (! is_object($value)) {
            throw new \InvalidArgumentException('Detail object required.');
        }

        return $value;
    }

    private function pack(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return ['type' => $value instanceof Carbon ? Carbon::class : \DateTimeImmutable::class, 'value' => $value->format('Y-m-d\TH:i:s.uP')];
        }
        if ($value instanceof SafeUrl) {
            return ['type' => SafeUrl::class, 'value' => $value->reveal()];
        }
        if ($value instanceof CursorEnvelope) {
            return ['type' => CursorEnvelope::class, 'value' => [$value->codecId, $value->schemaVersion, $value->serializedPayload]];
        }
        if ($value instanceof \BackedEnum) {
            return ['type' => $value::class, 'value' => $value->value];
        }
        if (is_array($value)) {
            return ['array' => array_map($this->pack(...), $value)];
        }
        if (is_object($value)) {
            if (! in_array($value::class, self::TYPES, true) && ! in_array($value::class, $this->extensionTypes, true)) {
                throw new \InvalidArgumentException('Unsupported detail value.');
            }

            $fields = get_object_vars($value);
            if ($value instanceof ProcurementSnapshot) {
                if ($value->initialPrice === null) {
                    unset($fields['initialPrice']);
                }
                if ($value->regionCode === null) {
                    unset($fields['regionCode']);
                }
                if ($value->lots === []) {
                    unset($fields['lots']);
                }
            }
            if ($value instanceof PurchaseItemRowData && $value->classifierFields === null) {
                unset($fields['classifierFields']);
            }
            if ($value instanceof PurchaseItemRowData || $value instanceof BidData || $value instanceof AwardData) {
                if ($value->lotNumber === null) {
                    unset($fields['lotNumber']);
                }
                if ($value->lotGuid === null) {
                    unset($fields['lotGuid']);
                }
            }
            if ($value instanceof PartyData && $value->attributes === null) {
                unset($fields['attributes']);
            }
            if ($value instanceof SupplierResultsData
                && ($value->awards === [] || (count($value->awards) === 1 && $value->award !== null && $value->awards[0] === $value->award))) {
                unset($fields['awards']);
            }
            if ($value instanceof DocumentReference && $value->kind === null) {
                unset($fields['kind']);
            }
            if ($value instanceof OrganizationData && $value->regionCode === null) {
                unset($fields['regionCode']);
            }
            if ($value instanceof DetailProgress) {
                if ($value->desktopTaskId === null) {
                    unset($fields['desktopTaskId']);
                }
                if (! $value->desktopTaskRejected) {
                    unset($fields['desktopTaskRejected']);
                }
            }
            if (($value instanceof DetailResult || $value instanceof StatusResult) && $value->desktopTaskId === null) {
                unset($fields['desktopTaskId']);
            }

            return ['type' => $value::class, 'value' => array_map($this->pack(...), $fields)];
        }

        return $value;
    }

    private function unpack(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (count($value) === 1 && isset($value['array']) && is_array($value['array'])) {
            return array_map($this->unpack(...), $value['array']);
        }
        if (count($value) !== 2 || ! isset($value['type']) || ! array_key_exists('value', $value) || ! is_string($value['type'])) {
            throw new \InvalidArgumentException('Invalid detail value schema.');
        }
        $type = $value['type'];
        $data = $value['value'];
        if (in_array($type, [Carbon::class, \DateTimeImmutable::class], true)) {
            if (! is_string($data) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}[+-]\d{2}:\d{2}$/D', $data)) {
                throw new \InvalidArgumentException('Invalid detail instant.');
            }

            return new $type($data);
        }
        if ($type === SafeUrl::class) {
            if (! is_string($data)) {
                throw new \InvalidArgumentException('Invalid URL.');
            }

            return new SafeUrl($data);
        }
        if ($type === CursorEnvelope::class) {
            if (! is_array($data) || array_keys($data) !== [0, 1, 2] || ! isset($data[0], $data[1], $data[2])
                || ! is_string($data[0]) || ! is_int($data[1]) || ! is_string($data[2])) {
                throw new \InvalidArgumentException('Invalid cursor.');
            }

            return new CursorEnvelope($data[0], $data[1], $data[2]);
        }
        if (in_array($type, [ProcurementPartyRole::class, BidStatus::class, AwardStatus::class, Completeness::class, SnapshotConsistency::class], true)) {
            if (! is_string($data)) {
                throw new \InvalidArgumentException('Invalid enum.');
            }

            return $type::from($data);
        }
        if ((! in_array($type, self::TYPES, true) && ! in_array($type, $this->extensionTypes, true)) || ! is_array($data)) {
            throw new \InvalidArgumentException('Unregistered detail type.');
        }
        if ($type === DetailProgress::class) {
            $data += ['rulesHash' => null, 'desktopTaskId' => null, 'desktopTaskRejected' => false];
        }
        if ($type === DetailResult::class || $type === StatusResult::class) {
            $data += ['desktopTaskId' => null];
        }
        if (! class_exists($type)) {
            throw new \InvalidArgumentException('Missing detail type.');
        }
        $class = new \ReflectionClass($type);
        if (! $class->isReadOnly()) {
            throw new \InvalidArgumentException('Immutable detail type required.');
        }
        if ($type === ProcurementSnapshot::class) {
            $data += ['initialPrice' => null, 'regionCode' => null, 'lots' => ['array' => []]];
        }
        if ($type === DocumentReference::class) {
            $data += ['kind' => null];
        }
        if ($type === OrganizationData::class) {
            $data += ['regionCode' => null];
        }
        if ($type === PurchaseItemRowData::class) {
            $data += ['characteristics' => null, 'classifierFields' => null, 'lotNumber' => null, 'lotGuid' => null];
        }
        if ($type === BidData::class || $type === AwardData::class) {
            $data += ['lotNumber' => null, 'lotGuid' => null];
        }
        if ($type === PartyData::class) {
            $data += ['attributes' => null];
        }
        if ($type === SupplierResultsData::class) {
            $data += ['awards' => ['array' => []]];
        }
        $params = $class->getConstructor()?->getParameters() ?? [];
        $isExtension = in_array($type, $this->extensionTypes, true);
        $keys = array_keys($data);
        $expected = array_map(fn (\ReflectionParameter $p): string => $p->getName(), $params);
        $missing = [];
        if ($isExtension) {
            if (array_diff($keys, $expected) !== []) {
                throw new \InvalidArgumentException('Detail fields mismatch.');
            }
            foreach ($params as $p) {
                $paramName = $p->getName();
                if (! array_key_exists($paramName, $data)) {
                    if (! $p->isOptional() || ! $p->isDefaultValueAvailable()) {
                        throw new \InvalidArgumentException('Detail fields mismatch.');
                    }
                    $missing[$paramName] = true;
                }
            }
        } else {
            sort($keys);
            sort($expected);
            if ($keys !== $expected) {
                throw new \InvalidArgumentException('Detail fields mismatch.');
            }
        }
        $args = [];
        foreach ($params as $p) {
            $paramName = $p->getName();
            if (isset($missing[$paramName])) {
                $args[] = $p->getDefaultValue();

                continue;
            }
            if (! array_key_exists($paramName, $data)) {
                throw new \LogicException("Missing detail field {$paramName}.");
            }
            $t = $p->getType();
            if (! $t instanceof \ReflectionNamedType) {
                throw new \LogicException('Unsupported detail schema type.');
            }
            $name = $t->getName();
            $raw = $data[$paramName];
            if ($isExtension && $name === 'array' && is_array($raw) && ! self::isArrayEnvelope($raw) && ! self::isTypeEnvelope($raw)) {
                $v = self::unpackRawJsonArray($raw);
            } else {
                $v = $this->unpack($raw);
            }
            // Version 1 checkpoints initially wrote supplier money as JSON numbers.
            if ((is_float($v) || is_int($v)) && (($type === BidData::class && $p->getName() === 'price')
                || ($type === AwardData::class && $p->getName() === 'finalPrice'))) {
                $v = number_format($v, 2, '.', '');
            }
            $valid = $v === null ? $t->allowsNull() : match ($name) {
                'string' => is_string($v), 'int' => is_int($v), 'bool' => is_bool($v), 'float' => is_float($v) || is_int($v),
                'array' => is_array($v), 'object' => is_object($v) && in_array($v::class, $this->extensionTypes, true),
                default => $v instanceof $name,
            };
            if (! $valid) {
                throw new \InvalidArgumentException('Invalid detail field type.');
            }
            $args[] = $v;
        }

        return $class->newInstanceArgs($args);
    }

    /**
     * @param  array<array-key, mixed>  $value
     */
    private static function isArrayEnvelope(array $value): bool
    {
        return count($value) === 1 && isset($value['array']) && is_array($value['array']);
    }

    /**
     * @param  array<array-key, mixed>  $value
     */
    private static function isTypeEnvelope(array $value): bool
    {
        return count($value) === 2 && isset($value['type']) && array_key_exists('value', $value) && is_string($value['type']);
    }

    /**
     * Accepts raw JSON arrays stored inside prc_revisions.snapshot['extension'] without weakening typed envelopes.
     *
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function unpackRawJsonArray(array $value): array
    {
        $result = [];
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                if (self::isTypeEnvelope($item)) {
                    throw new \InvalidArgumentException('Invalid detail value schema.');
                }
                $result[$key] = self::unpackRawJsonArray($item);
            } elseif (is_string($item) || is_int($item) || is_float($item) || is_bool($item) || $item === null) {
                $result[$key] = $item;
            } else {
                throw new \InvalidArgumentException('Invalid detail value schema.');
            }
        }

        return $result;
    }
}
