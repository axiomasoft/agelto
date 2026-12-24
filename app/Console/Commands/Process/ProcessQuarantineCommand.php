<?php

declare(strict_types=1);

namespace App\Console\Commands\Process;

use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\ControlAction;
use App\Repositories\Procurement\Process\Diagnostics\QuarantineReadRepository;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'process:quarantine')]
#[Signature('process:quarantine {--code= : Код ошибки} {--limit=20 : Число примеров от 1 до 200}')]
final class ProcessQuarantineCommand extends Command
{
    protected $description = 'Показать причины карантина и данные для ручного повтора';

    public function handle(QuarantineReadRepository $queries): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if (! is_int($limit) || $limit < 1 || $limit > 200) {
            $this->error('Укажите --limit от 1 до 200');

            return self::INVALID;
        }
        foreach ($queries->groups() as $row) {
            $this->line(implode(' ', [$row->string('stage'), $row->string('quarantine_tier'), $row->string('last_error_code'), $row->int('total')]));
        }
        $code = $this->option('code');
        foreach ($queries->items(is_string($code) ? $code : null, $limit) as $row) {
            $action = $row->string('state') === WorkState::FailedItem->value ? ControlAction::RetryFailedItem->value : ControlAction::RetryQuarantine->value;
            $this->line($row->string('quarantined_at').' '.$row->string('stage').' '.$row->string('error_summary'));
            $this->line('peak_memory_bytes='.($row->nullableInt('peak_memory_bytes') ?? 'unknown').' '.$row->string('context'));
            $this->line('process:control '.$action.' '.$row->string('id').' --expected='.$row->int('transition_seq').' --user=<оператор> --reason=<обоснование>');
        }

        return self::SUCCESS;
    }
}
