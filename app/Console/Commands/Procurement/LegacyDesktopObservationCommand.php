<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement;

use App\Services\Procurement\BrowseHub\LegacyDesktopMetrics;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[Description('Показать непрерывность наблюдения и прирост обращений к Desktop v1')]
#[AsCommand(name: 'browsehub:legacy-observation')]
#[Signature('browsehub:legacy-observation {--sample : Записать очередной снимок планировщика}')]
final class LegacyDesktopObservationCommand extends Command
{
    public function handle(LegacyDesktopMetrics $metrics): int
    {
        $result = $metrics->observe($this->option('sample') === true);
        $this->line(json_encode($result, JSON_THROW_ON_ERROR));

        return $result['status'] === 'unavailable' ? self::FAILURE : self::SUCCESS;
    }
}
