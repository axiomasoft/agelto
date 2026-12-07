<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Documents\Related;

use App\Models\Procurement\Ai\AnalysisRun;
use AzGuard\Filament\Concerns\AuthorizesResource;
use Filament\Resources\Resource;

final class DocumentAnalysisRunResource extends Resource
{
    use AuthorizesResource;

    protected static bool $isDiscovered = false;

    protected static ?string $azguardKey = 'analysis';

    protected static ?string $model = AnalysisRun::class;
}
