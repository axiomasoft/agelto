<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Ai\LlmRoutingPolicies\Pages;

use App\Filament\Resources\Procurement\Ai\LlmRoutingPolicies\LlmRoutingPolicyResource;
use Filament\Resources\Pages\CreateRecord;

class CreateLlmRoutingPolicy extends CreateRecord
{
    protected static string $resource = LlmRoutingPolicyResource::class;
}
