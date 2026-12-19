<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Enums\Llm\BuiltinProvider;
use App\Enums\Llm\TransportKind;
use App\Repositories\Procurement\Ai\Execution\ProviderCatalogRepository;
use Carbon\CarbonImmutable;
use ControLlm\Application\Execution\ProviderCodecs;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\Provider;
use Illuminate\Container\Container;

/**
 * Единый построитель профиля запуска из каталога БД (`llm_providers` / `llm_models` / `llm_accounts`).
 */
final class CatalogProfileBuilder
{
    public static function assertAllowedForNewWork(string $modelKey): void
    {
        LlmModel::assertAllowedModelKey($modelKey);

        if (! Container::getInstance()->bound('db')) {
            return;
        }

        $catalogModel = app(ProviderCatalogRepository::class)->model($modelKey);
        if ($catalogModel !== null && $catalogModel->eol_date !== null && $catalogModel->eol_date->lte(CarbonImmutable::today())) {
            throw new \InvalidArgumentException("Model '{$modelKey}' has reached EOL and cannot be provisioned for new work.");
        }
    }

    /** @return array<string, string> */
    public static function thinkingForVendor(string $vendor, ?string $effort): array
    {
        if ($effort === null || $effort === '' || $effort === 'none') {
            return [];
        }

        if ($vendor === 'gemini') {
            $level = match ($effort) {
                'xhigh', 'max' => 'high',
                default => $effort,
            };

            return ['level' => $level];
        }

        return ['effort' => $effort === 'max' ? 'xhigh' : $effort];
    }

    /**
     * @return array{context: PinnedLlmContext, pricing: PricingSnapshot, origin: string, credential_key: string, account: ?LlmAccount}|null
     */
    public static function resolve(
        string $selected,
        ProviderCodecs $codecs,
        string $routePolicyVersion,
        int $maxOutputCap = 16384,
    ): ?array {
        LlmModel::assertAllowedModelKey($selected);

        $account = null;
        $provider = null;
        $model = null;

        $namedAccount = app(ProviderCatalogRepository::class)->namedAccount($selected);

        if ($namedAccount !== null) {
            $account = app(ProviderCatalogRepository::class)->selectableAccount($namedAccount->id);
            if ($account === null) {
                return null;
            }
            $provider = $account->provider;
            self::assertDirectProvider($provider, $codecs);
            $model = app(ProviderCatalogRepository::class)->resolveModelForProvider($provider->code, $account);
            if ($model === false) {
                return null;
            }
        } else {
            $providerRow = app(ProviderCatalogRepository::class)->provider($selected);
            if ($providerRow !== null) {
                if (! $providerRow->is_active) {
                    return null;
                }
                self::assertDirectProvider($providerRow, $codecs);
                $provider = $providerRow;
                $account = app(ProviderCatalogRepository::class)->resolveDirectAccount($provider);
                if ($account === false) {
                    return null;
                }
                $model = app(ProviderCatalogRepository::class)->resolveModelForProvider($provider->code, $account);
                if ($model === false) {
                    return null;
                }
            } else {
                $modelRow = app(ProviderCatalogRepository::class)->activeModel($selected);
                if ($modelRow === null) {
                    return null;
                }
                if ($modelRow->eol_date !== null && $modelRow->eol_date->lte(CarbonImmutable::today())) {
                    throw new \InvalidArgumentException("Model '{$modelRow->model_key}' has reached EOL.");
                }
                $providerRow = app(ProviderCatalogRepository::class)->activeProvider($modelRow->vendor);
                if ($providerRow === null) {
                    return null;
                }
                self::assertDirectProvider($providerRow, $codecs);
                $provider = $providerRow;
                $account = app(ProviderCatalogRepository::class)->resolveDirectAccount($provider, $modelRow->id);
                if ($account === false) {
                    return null;
                }
                $model = $modelRow;
            }
        }

        if ($model === null) {
            throw new \InvalidArgumentException('llm.catalog: no active model for selected profile '.$selected);
        }

        $origin = $provider->base_url;
        if (! is_string($origin) || $origin === '') {
            throw new \InvalidArgumentException('llm.catalog: origin is required for selected profile '.$selected);
        }

        $apiVersion = $provider->connection_config->get('api_version');
        $resolvedApiVersion = is_string($apiVersion) && $apiVersion !== '' ? $apiVersion : 'v1';
        $accountName = $account !== null ? $account->budget_account_id : $provider->code.'-primary';
        $credentialKey = $account !== null ? ($account->credential_key ?? $provider->code) : $provider->code;
        $maxOutput = min($maxOutputCap, $model->max_output_tokens);

        $context = new PinnedLlmContext(
            provider: $provider->driver,
            account: $accountName,
            apiVersion: $resolvedApiVersion,
            model: $model->model_key,
            routePolicyVersion: $routePolicyVersion,
            options: ['max_output_tokens' => $maxOutput],
            thinking: self::thinkingForVendor($provider->driver, $model->default_effort),
        );

        $currency = $model->pricing['currency'] ?? null;
        $cacheStorage = $model->pricing['cache_storage_per_1m_hour'] ?? 0;
        $storagePerTokenHour = is_int($cacheStorage) ? $cacheStorage : (is_numeric($cacheStorage) ? (int) $cacheStorage : 0);
        $regionalRaw = $provider->connection_config->get('data_residency_multiplier');
        $regionalMultiplier = is_string($regionalRaw) && $regionalRaw !== '' ? $regionalRaw : '1.0';

        $pricing = new PricingSnapshot(
            currency: is_string($currency) && $currency !== '' ? $currency : 'USD',
            version: 'catalog/2',
            purpose: OperationPurpose::Generate,
            inputMaxTokens: $model->context_window_tokens,
            outputMaxTokens: $maxOutput,
            thinkingMaxTokens: $maxOutput,
            thinkingIncludedInOutput: $model->thinkingIncludedInOutput(),
            inputPerMillion: $model->inputPer1mMicros(),
            outputPerMillion: $model->outputPer1mMicros(),
            thinkingPerMillion: $model->thinkingPer1mMicros(),
            fixedCharge: 0,
            cacheCreateCharge: 0,
            storageTokenHoursMax: 0,
            storagePerTokenHour: $storagePerTokenHour,
            boundEvidence: 'db:llm_models:'.$model->model_key,
            validUntil: '2027-12-31T23:59:59Z',
            cachedInputPerMillion: $model->cachedInputPer1mMicros(),
            schemaVersion: $model->pricingSchemaVersion(),
            cacheWrite30mPerMillion: $model->cacheWrite30mPer1mMicros(),
            cacheWrite12hPerMillion: $model->cacheWrite12hPer1mMicros(),
            longContextThresholdTokens: $model->long_context_threshold_tokens,
            longContextInputMultiplier: $model->longContextInputMultiplier(),
            longContextOutputMultiplier: $model->longContextOutputMultiplier(),
            serviceTier: 'standard',
            tierMultiplier: '1.0',
            regionalMultiplier: $regionalMultiplier,
            plannedCacheTtl: null,
        );

        return [
            'context' => $context,
            'pricing' => $pricing,
            'origin' => $origin,
            'credential_key' => $credentialKey,
            'account' => $account,
        ];
    }

    private static function assertDirectProvider(Provider $provider, ProviderCodecs $codecs): void
    {
        if ($provider->code === BuiltinProvider::AgentHub->value || $provider->transport_kind === TransportKind::AgentHubGateway->value || ! $codecs->has($provider->driver)) {
            throw new \InvalidArgumentException('llm.catalog: provider has no activated owning transport.');
        }
    }
}
