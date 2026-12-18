<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Taxonomy;

final readonly class Term
{
    /** @param list<string> $aliases */
    public function __construct(
        public string $id,
        public string $kind,
        public string $code,
        public string $label,
        public string $definition,
        public array $aliases = [],
        public bool $ignored = false,
        public bool $includeInPrompt = true,
    ) {}

    /** @return array{kind:string,code:string,label:string,definition:string,aliases:list<string>} */
    public function prompt(): array
    {
        return ['kind' => $this->kind, 'code' => $this->code, 'label' => $this->label, 'definition' => $this->definition, 'aliases' => $this->aliases];
    }
}
