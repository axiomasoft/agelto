<?php

declare(strict_types=1);

namespace App\Console\Commands\Observability;

use App\Repositories\Observability\PulseStorageRepository;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(
    name: 'pulse:ensure-unlogged',
    description: 'Перевести таблицы Laravel Pulse в режим UNLOGGED на выделенном подключении PostgreSQL',
)]
final class PulseEnsureUnloggedCommand extends Command
{
    public function handle(ConfigRepository $config, PulseStorageRepository $repository): int
    {
        $rawConnection = $config->get('pulse.storage.database.connection');
        if (! is_string($rawConnection) || trim($rawConnection) === '') {
            $this->components->error('PULSE_DB_CONNECTION не задан: UNLOGGED запрещён на основном подключении.');

            return self::FAILURE;
        }

        $pulseConnection = trim($rawConnection);
        $rawDefault = $config->get('database.default');
        $defaultConnection = is_string($rawDefault) ? trim($rawDefault) : '';

        if ($pulseConnection === 'pgsql' || ($defaultConnection !== '' && $pulseConnection === $defaultConnection)) {
            $this->components->error(
                "Подключение [{$pulseConnection}] совпадает с основным подключением БД: SET UNLOGGED запрещён."
            );

            return self::FAILURE;
        }

        $pulseConfig = $config->get("database.connections.{$pulseConnection}");
        if (! is_array($pulseConfig)) {
            $this->components->error("Подключение [{$pulseConnection}] не определено в config/database.php.");

            return self::FAILURE;
        }

        if (($pulseConfig['driver'] ?? null) !== 'pgsql') {
            $this->components->error("Подключение [{$pulseConnection}] должно использовать драйвер pgsql.");

            return self::FAILURE;
        }

        $pulseDb = $this->resolveDatabaseName($pulseConfig);
        if ($pulseDb === '') {
            $this->components->error("Для подключения [{$pulseConnection}] не задано имя базы данных.");

            return self::FAILURE;
        }

        $forbiddenDatabases = $this->forbiddenDatabases($config, $defaultConnection);
        if (in_array($pulseDb, $forbiddenDatabases, true)) {
            $this->components->error(
                "База данных [{$pulseDb}] подключения [{$pulseConnection}] совпадает с защищённой основной БД: SET UNLOGGED запрещён."
            );

            return self::FAILURE;
        }

        try {
            $result = $repository->ensureUnlogged($pulseConnection, $forbiddenDatabases);
        } catch (InvalidArgumentException|RuntimeException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($result['converted'] !== []) {
            $this->components->info(sprintf(
                'Таблицы переведены в UNLOGGED в БД [%s]: %s.',
                $result['database'],
                implode(', ', $result['converted']),
            ));
        }

        if ($result['already_unlogged'] !== []) {
            $this->components->info(sprintf(
                'Таблицы уже в режиме UNLOGGED в БД [%s]: %s.',
                $result['database'],
                implode(', ', $result['already_unlogged']),
            ));
        }

        if ($result['missing'] !== []) {
            $this->components->warn(sprintf(
                'Таблицы Pulse не найдены в БД [%s]: %s.',
                $result['database'],
                implode(', ', $result['missing']),
            ));
        }

        return self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function forbiddenDatabases(ConfigRepository $config, string $defaultConnection): array
    {
        $databases = ['agelto'];

        $pgsqlConfig = $config->get('database.connections.pgsql');
        if (is_array($pgsqlConfig)) {
            $pgsqlDb = $this->resolveDatabaseName($pgsqlConfig);
            if ($pgsqlDb !== '') {
                $databases[] = $pgsqlDb;
            }
        }

        if ($defaultConnection !== '' && $defaultConnection !== 'pgsql') {
            $defaultConfig = $config->get("database.connections.{$defaultConnection}");
            if (is_array($defaultConfig)) {
                $defaultDb = $this->resolveDatabaseName($defaultConfig);
                if ($defaultDb !== '') {
                    $databases[] = $defaultDb;
                }
            }
        }

        return array_values(array_unique($databases));
    }

    /**
     * @param  array<mixed, mixed>  $connectionConfig
     */
    private function resolveDatabaseName(array $connectionConfig): string
    {
        $url = $connectionConfig['url'] ?? null;
        if (is_string($url) && trim($url) !== '') {
            $path = parse_url(trim($url), PHP_URL_PATH);
            if (is_string($path)) {
                $fromUrl = trim(ltrim($path, '/'));
                if ($fromUrl !== '') {
                    return $fromUrl;
                }
            }
        }

        $database = $connectionConfig['database'] ?? null;

        return is_string($database) ? trim($database) : '';
    }
}
