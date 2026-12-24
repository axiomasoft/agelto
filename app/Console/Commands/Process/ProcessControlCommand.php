<?php

declare(strict_types=1);

namespace App\Console\Commands\Process;

use App\Dto\Procurement\Process\Governance\OperatorCommandResult;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Governance\ControlAction;
use App\Enums\Procurement\Process\Governance\OperatorCommandStatus;
use App\Models\User;
use App\Repositories\Admin\AdministratorRepository;
use App\Services\Procurement\Process\Diagnostics\ProcessOperatorCommands;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * CLI тех же typed operator commands, что и UI: действие идёт от имени
 * существующего пользователя, поэтому RBAC и audit actor не обходятся. Код 0 — команда settled
 * (applied/unchanged/duplicate), 1 — отказ без записей, 2 — неверные аргументы/нет прав.
 */
#[Description('Typed operator command Process-ядра: pause, resume, cancel-work, cancel-run, retry-fault, retry-quarantine, retry-failed-item, release-reviewed-listing, release-reviewed-work, ack-incident, release-handler-hold')]
#[AsCommand(name: 'process:control')]
#[Signature('process:control {action : pause|resume|cancel-work|cancel-run|retry-fault|retry-quarantine|retry-failed-item|release-reviewed-listing|release-reviewed-work|ack-incident|release-handler-hold} {target : scope key, work id, run id, incident id или handler hold (id|stage:handler_version)} {--user= : id или email оператора} {--reason= : причина для audit} {--expected= : ожидаемая control_version либо transition_seq} {--command-id= : UUID команды для dedup retry-fault/retry-failed-item}')]
final class ProcessControlCommand extends Command
{
    public function __construct(private readonly AdministratorRepository $admins)
    {
        parent::__construct();
    }

    public function handle(ProcessOperatorCommands $commands): int
    {
        $rawAction = (string) $this->argument('action');
        $action = ControlAction::tryFrom($rawAction);
        $target = (string) $this->argument('target');
        $reason = trim((string) $this->option('reason'));
        $expected = $this->option('expected');
        $actor = $this->actor();

        if ($action === null) {
            $this->error("Неизвестное действие '{$rawAction}'. Допустимо: ".implode(', ', array_column(ControlAction::cases(), 'value')).'.');

            return self::INVALID;
        }
        if ($actor === null) {
            $this->error('Не найден существующий оператор для --user (укажите numeric ID или email).');

            return self::INVALID;
        }
        if ($reason === '') {
            $this->error('Не указана причина для audit: передайте непустой --reason.');

            return self::INVALID;
        }
        if (! is_string($expected) || preg_match('/^\d+$/D', $expected) !== 1) {
            $this->error('Ожидаемая версия --expected должна быть неотрицательным целым числом.');

            return self::INVALID;
        }
        $version = (int) $expected;

        try {
            $result = match ($action) {
                ControlAction::Pause => $commands->pauseScope($actor, $target, $version, $reason),
                ControlAction::Resume => $commands->resumeScope($actor, $target, $version, $reason),
                ControlAction::ReleaseReviewedListing => $commands->releaseReviewedListing($actor, new WorkId(new ProcessUuid($target)), $version, $reason),
                ControlAction::ReleaseReviewedWork => $commands->releaseReviewedWork($actor, new WorkId(new ProcessUuid($target)), $version, $reason),
                ControlAction::CancelWork => $commands->cancelWork($actor, new WorkId(new ProcessUuid($target)), $version, $reason),
                ControlAction::CancelRun => $commands->cancelRun($actor, new ProcessUuid($target), $version, $reason),
                ControlAction::RetryFault,
                ControlAction::RetryQuarantine => $commands->retryHandlerFaultedWork($actor, new WorkId(new ProcessUuid($target)), $version, new ProcessUuid($this->commandId()), $reason, quarantine: $action === ControlAction::RetryQuarantine),
                ControlAction::RetryFailedItem => $commands->retryFailedItem($actor, new WorkId(new ProcessUuid($target)), $version, new ProcessUuid($this->commandId()), $reason),
                ControlAction::AckIncident => $commands->acknowledgeIncident($actor, new ProcessUuid($target), $version, $reason),
                ControlAction::ReleaseHandlerHold => $commands->releaseHandlerHold($actor, $target, $version, $reason),
            };
        } catch (AuthorizationException $exception) {
            $this->error($exception->getMessage());

            return self::INVALID;
        } catch (\InvalidArgumentException $exception) {
            $this->error('Неверный аргумент: '.$exception->getMessage());

            return self::INVALID;
        }

        return $this->report($action->value, $result);
    }

    private function report(string $action, OperatorCommandResult $result): int
    {
        $line = "{$action}: {$result->status->value}";
        if ($result->controlVersion !== null) {
            $line .= " (control_version {$result->controlVersion})";
        }
        if ($result->successor !== null) {
            $line .= " (successor {$result->successor->value->value})";
        }
        if ($result->status->isSettled()) {
            $this->info($line);

            return self::SUCCESS;
        }
        if ($result->status === OperatorCommandStatus::VersionConflict && $result->controlVersion === null) {
            $line .= ' (перечитайте актуальный transition_seq / control_version и повторите команду)';
        }
        $this->error($line);

        return self::FAILURE;
    }

    private function actor(): ?User
    {
        $identifier = trim((string) $this->option('user'));
        if ($identifier === '') {
            return null;
        }

        return $this->admins->actor($identifier);
    }

    private function commandId(): string
    {
        $given = $this->option('command-id');

        return is_string($given) && $given !== '' ? Str::lower($given) : Str::lower((string) Str::uuid());
    }
}
