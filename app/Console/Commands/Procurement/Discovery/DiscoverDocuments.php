<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement\Discovery;

use App\Services\Procurement\Discovery\Execution\Runner;
use App\Services\Procurement\Discovery\Execution\RunRequest;
use App\Services\Procurement\Discovery\Operator\ManualQueue;
use App\Services\Procurement\Discovery\Text;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'documents:discover')]
final class DiscoverDocuments extends Command
{
    protected $signature = 'documents:discover {--year=} {--seed=42} {--limit=20} {--mode=sample}
        {--goal=} {--count=} {--command-id=} {--resume=} {--dry-run} {--drain-manual}';

    protected $description = 'Локальная выборка и ручные заявки Discovery';

    public function handle(Runner $runner): int
    {
        try {
            $resume = $this->option('resume');
            if ($this->option('drain-manual')) {
                if ($resume !== null || $this->option('dry-run')) {
                    throw new InvalidArgumentException('invalid_drain');
                }
                $report = app(ManualQueue::class)->drain($this->number('limit'));
            } elseif ($resume !== null) {
                if ($this->option('dry-run')) {
                    throw new InvalidArgumentException('invalid_resume');
                }
                $report = $runner->resume($resume);
            } else {
                $request = new RunRequest(
                    (string) ($this->option('command-id') ?? Str::uuid()),
                    $this->number('year'), $this->number('seed'), $this->number('limit'),
                    (string) $this->option('mode'), $this->option('goal'),
                    $this->option('count') === null ? null : $this->number('count'),
                );
                $report = $runner->start($request, (bool) $this->option('dry-run'));
            }
            $this->line(Text::json($report));

            return self::SUCCESS;
        } catch (DomainException|InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    private function number(string $name): int
    {
        $value = filter_var($this->option($name), FILTER_VALIDATE_INT);

        return is_int($value) ? $value : throw new InvalidArgumentException('invalid_'.$name);
    }
}
