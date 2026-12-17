<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement\Ai;

use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubConnection;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/**
 * Проверка и синхронизация `llm_providers.base_url` для провайдера `agenthub`
 * с каноническим `AGENTHUB_BASE_URL` из конфигурации (`llm.agenthub.connections.<id>.origin`).
 */
#[AsCommand(name: 'llm:agenthub:sync-url')]
final class SyncAgentHubProviderUrlCommand extends Command
{
    protected $signature = 'llm:agenthub:sync-url
        {connection=default : AgentHub connection identifier}
        {--check : только проверить расхождение без записи в БД}
        {--reason= : причина синхронизации для аудита (обязательна при обновлении)}';

    protected $description = 'Проверка и синхронизация llm_providers.base_url с AGENTHUB_BASE_URL';

    public function handle(): int
    {
        $connectionId = trim((string) $this->argument('connection')) ?: 'default';

        try {
            $connection = AgeltoAgentHubConnection::configured($connectionId);
        } catch (Throwable $e) {
            $this->error("Конфигурация AgentHub '{$connectionId}' невалидна: {$e->getMessage()}");

            return self::FAILURE;
        }

        if (! Schema::hasTable('llm_providers')) {
            $this->error('Таблица llm_providers не найдена.');

            return self::FAILURE;
        }

        $provider = DB::table('llm_providers')->where('code', 'agenthub')->first();
        if ($provider === null) {
            $this->error("Провайдер 'agenthub' не найден в llm_providers.");

            return self::FAILURE;
        }

        $currentUrl = rtrim((string) ($provider->base_url ?? ''), '/');
        $expectedUrl = rtrim($connection->origin, '/');

        if ($currentUrl === $expectedUrl) {
            $this->info("llm_providers.base_url для 'agenthub' синхронизирован: {$expectedUrl}");

            return self::SUCCESS;
        }

        if ((bool) $this->option('check')) {
            $this->error("Расхождение llm_providers.base_url: в БД '{$currentUrl}', в AGENTHUB_BASE_URL '{$expectedUrl}'.");

            return self::FAILURE;
        }

        $reason = trim((string) $this->option('reason'));
        if ($reason === '') {
            $this->error('Укажите причину синхронизации через --reason="..." для аудита.');

            return self::INVALID;
        }

        DB::table('llm_providers')
            ->where('id', $provider->id)
            ->update([
                'base_url' => $expectedUrl,
                'updated_at' => now(),
            ]);

        Log::info('ops.agenthub.base_url.synced', [
            'connection' => $connectionId,
            'provider_id' => $provider->id,
            'before' => $currentUrl,
            'after' => $expectedUrl,
            'reason' => $reason,
        ]);

        $this->info("Синхронизирован llm_providers.base_url: '{$currentUrl}' -> '{$expectedUrl}'");

        return self::SUCCESS;
    }
}
