<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Contract;

/**
 * Структурированная ошибка валидации предложения `tech-spec-proposal/2` (S03, 02.2b).
 */
final readonly class ProposalValidationError
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public ProposalErrorCode $code,
        public string $path,
        public string $message,
        public ?string $claimId = null,
        public ?string $fragmentId = null,
        public ?string $sourceExcerpt = null,
        public array $context = [],
    ) {}

    /**
     * @return array{
     *     code: string,
     *     layer: string,
     *     path: string,
     *     message: string,
     *     claim_id: ?string,
     *     fragment_id: ?string,
     *     source_excerpt: ?string,
     *     context: array<string, mixed>
     * }
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code->value,
            'layer' => $this->code->layer(),
            'path' => $this->path,
            'message' => $this->message,
            'claim_id' => $this->claimId,
            'fragment_id' => $this->fragmentId,
            'source_excerpt' => $this->sourceExcerpt,
            'context' => $this->context,
        ];
    }
}
