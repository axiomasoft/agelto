<?php

declare(strict_types=1);

namespace App\Repositories\Cleanup;

use App\Services\Cleanup\CleanupPolicy;
use App\Services\Cleanup\CleanupRegistry;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use Spatie\LaravelSettings\Factories\SettingsRepositoryFactory;
use Spatie\LaravelSettings\SettingsRepositories\SettingsRepository;

final readonly class CleanupPolicyRepository
{
    private const string GROUP = 'cleanup';

    private SettingsRepository $store;

    public function __construct(private CleanupRegistry $registry)
    {
        $this->store = SettingsRepositoryFactory::create('procurement');
    }

    /** @return array<array-key,mixed> */
    public function overrides(): array
    {
        return $this->store->getPropertiesInGroup(self::GROUP);
    }

    /** @param array<array-key,mixed>|null $overrides */
    public function get(string $key, ?array $overrides = null): CleanupPolicy
    {
        $defaults = $this->registry->all()[$key]['defaults'] ?? throw new InvalidArgumentException($key);
        $defaults['ttl_hours'] = match ($key) {
            'documents.blobs' => Config::string('documents.retention.policy') === 'after_analysis'
                ? Config::integer('documents.retention.after_analysis_hours') : 0,
            'documents.representations' => Config::integer('documents.retention.representation_days') * 24,
            'documents.temporary' => (int) ceil(Config::integer('documents.temporary_stale_seconds') / 3600),
            'analysis.diagnostics' => Config::integer('llm.analysis_runtime.retention_days', 30) * 24,
            default => $defaults['ttl_hours'],
        };
        $override = ($overrides ?? $this->overrides())[$key] ?? [];
        if (! is_array($override)) {
            throw new InvalidArgumentException('Некорректная политика очистки.');
        }

        return CleanupPolicy::from(array_replace($defaults, $override));
    }

    public function save(string $key, CleanupPolicy $policy): void
    {
        if (! isset($this->registry->all()[$key]) || in_array($key, $this->store->getLockedProperties(self::GROUP), true)) {
            throw new InvalidArgumentException('Обработчик не зарегистрирован или настройка заблокирована.');
        }
        $this->store->updatePropertiesPayload(self::GROUP, [$key => $policy->toArray()]);
    }
}
