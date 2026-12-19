<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Document\Storage;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Document\StorageDomainKey;
use InvalidArgumentException;

final readonly class StorageDomainRef
{
    public const string IMPORT_PREFIX = 'documents.import:';

    private function __construct(public string $key, public ProcessUuid $id)
    {
        self::validate($key);
    }

    public static function configured(StorageDomainKey|string $domain): self
    {
        $key = $domain instanceof StorageDomainKey ? $domain->value : $domain;

        return new self($key, ProcessUuid::derived('storage-domain:'.$key));
    }

    public static function forImport(string $disk): self
    {
        $key = self::IMPORT_PREFIX.$disk;

        return new self($key, ProcessUuid::derived($key));
    }

    public static function validate(string $key): void
    {
        if (preg_match('/^[a-z][a-z0-9_.:-]{0,95}$/D', $key) !== 1) {
            throw new InvalidArgumentException('Invalid storage domain policy.');
        }
    }
}
