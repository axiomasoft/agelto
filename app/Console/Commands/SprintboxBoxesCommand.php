<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Integrations\Sprintbox\Dto\BoxDto;
use App\Integrations\Sprintbox\Exceptions\SprintboxException;
use App\Integrations\Sprintbox\SprintboxClient;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'sprintbox:boxes')]
class SprintboxBoxesCommand extends Command
{
    protected $signature = 'sprintbox:boxes
        {action=list : Action: list, show, add, delete, start, stop, restart, services, distributives, task}
        {target? : Box name (for show/delete/start/stop/restart) or task ID (for task)}
        {--service=box_jun_202602 : Service code for add}
        {--distributive=ubuntu2404 : OS distributive for add}
        {--arch=x64 : Architecture for add}
        {--desc= : Box description for add}
        {--pubkey= : SSH public key for add}
        {--wait : Wait for async task completion}
        {--force : Confirm destructive delete without prompt}
        {--json : Output as JSON}';

    protected $description = 'Manage Sprintbox VDS boxes via Sprintbox Customer API';

    public function handle(SprintboxClient $client): int
    {
        $action = (string) $this->argument('action');
        $target = $this->argument('target');
        $targetStr = is_string($target) ? trim($target) : '';

        try {
            return match ($action) {
                'list' => $this->handleList($client),
                'show' => $this->handleShow($client, $targetStr),
                'add' => $this->handleAdd($client),
                'delete' => $this->handleBoxAsyncAction($client, 'delete', $targetStr),
                'start' => $this->handleBoxAsyncAction($client, 'start', $targetStr),
                'stop' => $this->handleBoxAsyncAction($client, 'stop', $targetStr),
                'restart' => $this->handleBoxAsyncAction($client, 'restart', $targetStr),
                'services' => $this->handleServices($client),
                'distributives' => $this->handleDistributives($client),
                'task' => $this->handleTask($client, $targetStr),
                default => $this->failAction("Unknown action: {$action}"),
            };
        } catch (SprintboxException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function handleList(SprintboxClient $client): int
    {
        $boxes = $client->boxes()->list();

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode(
                array_map(static fn (BoxDto $box): array => self::redacted($box->raw), $boxes),
                JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT,
            ));

            return self::SUCCESS;
        }

        $rows = array_map(static fn (BoxDto $box): array => [
            $box->name,
            $box->description,
            $box->primaryIpv4() ?? '-',
            $box->stateDescription,
            $box->distributive,
            $box->cpuCount.'c / '.$box->memoryMb.'MB',
            implode(', ', array_map(static fn ($s): string => $s->name, $box->services)),
        ], $boxes);

        $this->table(
            ['Box', 'Description', 'IPv4', 'State', 'OS', 'Spec', 'Services'],
            $rows,
        );

        return self::SUCCESS;
    }

    private function handleShow(SprintboxClient $client, string $boxName): int
    {
        if ($boxName === '') {
            return $this->failAction('Box name is required for show.');
        }

        $box = $client->boxes()->show($boxName);
        $this->line((string) json_encode(self::redacted($box->raw), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }

    private function handleAdd(SprintboxClient $client): int
    {
        $params = [
            'service' => (string) $this->option('service'),
            'distributive' => (string) $this->option('distributive'),
            'arch' => (string) $this->option('arch'),
        ];

        $desc = $this->option('desc');
        if (is_string($desc) && $desc !== '') {
            $params['box_desc'] = $desc;
        }

        $pubkey = $this->option('pubkey');
        if (is_string($pubkey) && $pubkey !== '') {
            $params['pubkey'] = $pubkey;
        }

        $task = $client->boxes()->add($params);
        $this->info("Task created: {$task->id}");

        if ((bool) $this->option('wait')) {
            $status = $client->waitForTask($task->id);
            $this->line("Task {$status->id}: {$status->status}");

            return $status->isFinished() ? self::SUCCESS : self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function handleBoxAsyncAction(SprintboxClient $client, string $action, string $boxName): int
    {
        if ($boxName === '') {
            return $this->failAction("Box name is required for {$action}.");
        }

        if ($action === 'delete' && ! (bool) $this->option('force')) {
            if (! $this->input->isInteractive()) {
                return $this->failAction('Refusing to delete box without --force in non-interactive mode.');
            }
            if (! $this->confirm("Delete Sprintbox VDS '{$boxName}'? This action is irreversible.", false)) {
                return $this->failAction('Delete aborted.');
            }
        }

        $task = match ($action) {
            'delete' => $client->boxes()->delete($boxName),
            'start' => $client->boxes()->start($boxName),
            'stop' => $client->boxes()->stop($boxName),
            'restart' => $client->boxes()->restart($boxName),
            default => throw new SprintboxException("Unsupported action: {$action}"),
        };

        $this->info("Task created ({$action} {$boxName}): {$task->id}");

        if ((bool) $this->option('wait')) {
            $status = $client->waitForTask($task->id);
            $this->line("Task {$status->id}: {$status->status}");

            return $status->isFinished() ? self::SUCCESS : self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function handleServices(SprintboxClient $client): int
    {
        $services = $client->catalog()->services();
        $rows = array_map(static fn ($s): array => [$s->name, $s->description, (string) $s->fee], $services);
        $this->table(['Name', 'Description', 'Fee'], $rows);

        return self::SUCCESS;
    }

    private function handleDistributives(SprintboxClient $client): int
    {
        $distributives = $client->catalog()->distributives();
        $rows = array_map(
            static fn ($d): array => [$d->name, $d->description, $d->x64 ? 'yes' : 'no', $d->x86 ? 'yes' : 'no'],
            $distributives,
        );
        $this->table(['Name', 'Description', 'x64', 'x86'], $rows);

        return self::SUCCESS;
    }

    private function handleTask(SprintboxClient $client, string $taskId): int
    {
        if ($taskId === '') {
            return $this->failAction('Task ID is required.');
        }

        $status = $client->tasks()->status($taskId);
        $this->line("Task {$status->id}: {$status->status}");

        return $status->isFailed() ? self::FAILURE : self::SUCCESS;
    }

    private function failAction(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }

    /**
     * Вывод команды попадает в логи планировщика и CI, поэтому пароли (например, `vnc_password`) не печатаются.
     *
     * @param  array<array-key, mixed>  $raw
     * @return array<array-key, mixed>
     */
    private static function redacted(array $raw): array
    {
        foreach ($raw as $key => $value) {
            if (is_string($key) && preg_match('/pass(word)?|secret|token|private_?key/i', $key) === 1) {
                $raw[$key] = '***';
            } elseif (is_array($value)) {
                $raw[$key] = self::redacted($value);
            }
        }

        return $raw;
    }
}
