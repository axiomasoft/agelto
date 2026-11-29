<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Estimates\Related;

use App\Models\Procurement\Ai\AnalysisRun;
use AzGuard\Filament\Concerns\AuthorizesResource;
use Filament\Resources\Resource;

final class EstimateRunResource extends Resource
{
    use AuthorizesResource;

    protected static bool $isDiscovered = false;

    protected static ?string $azguardKey = 'estimate';

    protected static ?string $model = AnalysisRun::class;
}
