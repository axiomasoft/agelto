<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Catalog;

use App\Dto\Procurement\Network\Control\HttpRouteBinding;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;

/** Ссылка consumer snapshot на перенесённый профиль; secrets и selection здесь отсутствуют. */
final readonly class ProfileBindings
{
    /** @var array<string, HttpRouteBinding> */
    public array $bindings;

    /** @param list<HttpRouteBinding> $bindings */
    public function __construct(array $bindings, public ?ProcessUuid $profileId = null, public bool $random = false,
        public bool $directOnly = false)
    {
        $indexed = [];
        foreach ($bindings as $binding) {
            if (isset($indexed[$binding->id->value])) {
                throw new \InvalidArgumentException('Duplicate consumer route reference.');
            }
            $indexed[$binding->id->value] = $binding;
        }
        $this->bindings = $indexed;
    }
}
