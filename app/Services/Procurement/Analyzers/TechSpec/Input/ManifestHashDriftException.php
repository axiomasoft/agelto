<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Input;

use RuntimeException;

/**
 * Немедленная остановка операции при изменении `content_hash` для того же `representation_id` (S03: `input_changed`).
 */
final class ManifestHashDriftException extends RuntimeException
{
    public const string ERROR_CODE = 'input_changed';

    public function __construct(
        public readonly int $representationId,
        public readonly string $expectedHash,
        public readonly string $actualHash,
        ?string $message = null,
    ) {
        parent::__construct(
            $message ?? sprintf(
                'Representation %d content_hash drift detected (%s): expected %s, got %s.',
                $this->representationId,
                self::ERROR_CODE,
                $this->expectedHash,
                $this->actualHash,
            ),
        );
    }
}
