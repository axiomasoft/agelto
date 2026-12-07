<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement;

use App\Services\Procurement\Proxyma\Migration\Cutover;
use App\Services\Procurement\Proxyma\Migration\CutoverJournal;
use App\Services\Procurement\Proxyma\Migration\Inventory;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'proxyma:cutover')]
final class ProxymaCutoverCommand extends Command
{
    protected $signature = 'proxyma:cutover {action : inventory|run|resume|rollback} {id}
        {--generation= : Expected selector generation} {--wait-ms=1000 : Bounded drain horizon, 0..60000}
        {--map= : Private JSON endpoint mapping file} {--key-file= : Private HMAC key file}';

    protected $description = 'Drained single-authority cutover; rollback only before the first durable claim';

    public function handle(): int
    {
        // Validate CLI inputs before entering cutover logic so argument typos never trigger false-alarm cutover errors.
        $action = (string) $this->argument('action');
        if (! in_array($action, ['inventory', 'run', 'resume', 'rollback'], true)) {
            $this->error("Unsupported cutover action '{$action}'. Allowed: inventory, run, resume, rollback.");

            return self::INVALID;
        }
        $keyFile = (string) $this->option('key-file');
        if ($keyFile === '' || ! is_file($keyFile) || ! is_readable($keyFile)) {
            $this->error('--key-file is required and must point to a readable file.');

            return self::INVALID;
        }
        $key = @file_get_contents($keyFile);
        if ($key === false || $key === '') {
            $this->error('Unable to read non-empty HMAC key from --key-file.');

            return self::INVALID;
        }

        $generation = false;
        $wait = 0;
        $endpointMap = [];
        if ($action !== 'inventory') {
            $generation = filter_var($this->option('generation'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $wait = filter_var($this->option('wait-ms'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 60000]]);
            if ($generation === false) {
                $this->error('--generation must be an integer >= 1.');

                return self::INVALID;
            }
            if ($wait === false) {
                $this->error('--wait-ms must be an integer between 0 and 60000.');

                return self::INVALID;
            }
            if ($action === 'run') {
                try {
                    $endpointMap = $this->endpointMap();
                } catch (\DomainException|\JsonException $exception) {
                    $this->error('Invalid --map file: '.$exception->getMessage());

                    return self::INVALID;
                }
            }
        }

        // Files are read before entering SQL; no credentials or source rows are printed.
        try {
            $inventory = new Inventory(DB::connection(), $key);
            if ($action === 'inventory') {
                $this->line(json_encode($inventory->dryRun(), JSON_THROW_ON_ERROR));

                return self::SUCCESS;
            }
            $cutover = new Cutover(new CutoverJournal($inventory));
            $id = (string) $this->argument('id');
            $result = match ($action) {
                'run' => $cutover->run($id, $endpointMap, $generation, $wait),
                'resume' => $cutover->resume($id, $generation),
                'rollback' => $cutover->rollback($id, $generation, $wait),
            };
            $this->line($result);

            return in_array($result, ['accepted', 'rolled_back'], true) ? self::SUCCESS : self::FAILURE;
        } catch (\Throwable) {
            $this->error('Cutover stopped; inspect the persisted journal and selector. Do not resume stale workers.');

            return self::FAILURE;
        }
    }

    /** @return array<int, array{endpoint_id: string, protocol: string}> */
    private function endpointMap(): array
    {
        $mapFile = (string) $this->option('map');
        if ($mapFile === '' || ! is_file($mapFile) || ! is_readable($mapFile)) {
            throw new \DomainException('Endpoint mapping file is missing or unreadable.');
        }
        $json = @file_get_contents($mapFile);
        if ($json === false) {
            throw new \DomainException('Endpoint mapping file is unreadable.');
        }
        $value = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($value)) {
            throw new \DomainException('Endpoint mapping must be an object keyed by proxy ID.');
        }
        $map = [];
        foreach ($value as $id => $entry) {
            if (! is_int($id) || $id < 1 || ! is_array($entry)
                || ! is_string($entry['endpoint_id'] ?? null) || ! is_string($entry['protocol'] ?? null)) {
                throw new \DomainException('Invalid endpoint mapping.');
            }
            $map[$id] = ['endpoint_id' => $entry['endpoint_id'], 'protocol' => $entry['protocol']];
        }

        return $map;
    }
}
