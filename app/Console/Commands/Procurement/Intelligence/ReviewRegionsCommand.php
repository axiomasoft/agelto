<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement\Intelligence;

use App\Services\Procurement\Intelligence\Ir\Vision\AgentHubRegion;
use App\Services\Procurement\Intelligence\Ir\Vision\RegionProcessor;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

#[AsCommand(name: 'intel:ir:regions')]
#[Signature('intel:ir:regions {version} {--user=} {--send : Send at most one queued text fragment via the configured subscription target}')]
final class ReviewRegionsCommand extends Command
{
    public function handle(RegionProcessor $processor): int
    {
        $version = filter_var($this->argument('version'), FILTER_VALIDATE_INT);
        $actor = filter_var($this->option('user'), FILTER_VALIDATE_INT);
        if (! is_int($version) || ! is_int($actor) || min($version, $actor) < 1) {
            return self::INVALID;
        }
        try {
            $result = $processor->run($version, $actor, $this->option('send') ? AgentHubRegion::sender() : null);
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));

            return $result['unresolved'] || $result['blocked'] ? self::FAILURE : self::SUCCESS;
        } catch (Throwable) {
            $this->error('Доразбор остановлен. Проверьте права, квитанцию IR, доступность цели и незавершённые отправки.');

            return self::FAILURE;
        }
    }
}
