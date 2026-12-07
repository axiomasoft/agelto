<?php

declare(strict_types=1);

namespace App\Exceptions\Procurement\Document;

/** Confirmed object integrity mismatch (size or SHA-256); caller must reject rather than defer as storage outage. */
final class BlobIntegrityMismatchException extends \RuntimeException {}
