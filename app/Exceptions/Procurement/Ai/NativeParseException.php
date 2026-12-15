<?php

declare(strict_types=1);

namespace App\Exceptions\Procurement\Ai;

use App\Enums\Procurement\Estimate\EstimatePipelineFailure;

/**
 * Thrown when Track 1 deterministic native estimate parsing cannot interpret a
 * `structured_xml` representation cleanly so the caller can log `native_parser_fallback`
 * and route the document into LLM Screening / Track 3.
 */
final class NativeParseException extends \RuntimeException
{
    public function __construct(
        public readonly string $reasonCode,
        string $message,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function failure(): EstimatePipelineFailure
    {
        return EstimatePipelineFailure::fromNativeReasonCode($this->reasonCode);
    }
}
