<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use Carbon\CarbonImmutable;
use ControLlm\Application\Execution\ProviderCodecs;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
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

        $catalogModel = LlmModel::query()->where('model_key', $modelKey)->first();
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

        $namedAccount = LlmAccount::query()
            ->with('provider')
            ->where('execution_via', 'direct_api')
            ->where(static function ($query) use ($selected): void {
                $query->where('label', $selected)->orWhere('budget_account_id', $selected);
            })
            ->first();

        if ($namedAccount !== null) {
            $account = LlmAccount::query()
                ->selectable()
                ->with('provider')
                ->whereKey($namedAccount->id)
                ->first();
            if ($account === null) {
                return null;
            }
            $provider = $account->provider;
            self::assertDirectProvider($provider, $codecs);
            $model = self::resolveModelForProvider($provider->code, $account);
            if ($model === false) {
                return null;
            }
        } else {
            $providerRow = Provider::query()->where('code', $selected)->first();
            if ($providerRow !== null) {
                if (! $providerRow->is_active) {
                    return null;
                }
                self::assertDirectProvider($providerRow, $codecs);
                $provider = $providerRow;
                $account = self::resolveDirectAccount($provider);
                if ($account === false) {
                    return null;
                }
                $model = self::resolveModelForProvider($provider->code, $account);
                if ($model === false) {
                    return null;
                }
            } else {
                $modelRow = LlmModel::query()
                    ->where('model_key', $selected)
                    ->where('is_active', true)
                    ->first();
                if ($modelRow === null) {
                    return null;
                }
                if ($modelRow->eol_date !== null && $modelRow->eol_date->lte(CarbonImmutable::today())) {
                    throw new \InvalidArgumentException("Model '{$modelRow->model_key}' has reached EOL.");
                }
                $providerRow = Provider::query()->where('code', $modelRow->vendor)->where('is_active', true)->first();
                if ($providerRow === null) {
                    return null;
                }
                self::assertDirectProvider($providerRow, $codecs);
                $provider = $providerRow;
                $account = self::resolveDirectAccount($provider, $modelRow->id);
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
        if ($provider->code === 'agenthub' || $provider->transport_kind === 'agenthub_gateway' || ! $codecs->has($provider->driver)) {
            throw new \InvalidArgumentException('llm.catalog: provider has no activated owning transport.');
        }
    }

    /**
     * Возвращает: LlmAccount если настроен и доступен (с учётом target-ограничений при их наличии),
     * null если ни одного direct_api аккаунта ещё не заведено, или false если аккаунты/их цели
     * заведены, но все отключены/на cooldown/не допускают запрашиваемую модель.
     */
    private static function resolveDirectAccount(Provider $provider, ?int $modelId = null): LlmAccount|null|false
    {
        $hasAccounts = LlmAccount::query()
            ->where('provider_id', $provider->id)
            ->where('execution_via', 'direct_api')
            ->exists();

        if (! $hasAccounts) {
            return null;
        }

        $selectableAccounts = LlmAccount::query()
            ->selectable()
            ->where('provider_id', $provider->id)
            ->where('execution_via', 'direct_api')
            ->orderBy('label')
            ->get();

        foreach ($selectableAccounts as $candidate) {
            if (! ExecutionTarget::query()->where('account_id', $candidate->id)->exists()) {
                return $candidate;
            }

            $targetQuery = ExecutionTarget::query()
                ->selectable()
                ->where('account_id', $candidate->id)
                ->whereHas('model', static function ($query): void {
                    $query->whereNull('eol_date')
                        ->orWhere('eol_date', '>', CarbonImmutable::today()->toDateString());
                });

            if ($modelId !== null) {
                $targetQuery->where('model_id', $modelId);
            }

            if ($targetQuery->exists()) {
                return $candidate;
            }
        }

        return false;
    }

    /**
     * Возвращает: LlmModel, null если в каталоге нет активных моделей провайдера, или false если
     * у аккаунта явно настроены цели (targets), но все они отключены, на cooldown или EOL.
     */
    private static function resolveModelForProvider(string $providerCode, ?LlmAccount $account): LlmModel|null|false
    {
        if ($account !== null && ExecutionTarget::query()->where('account_id', $account->id)->exists()) {
            $target = ExecutionTarget::query()
                ->with('model')
                ->selectable()
                ->where('account_id', $account->id)
                ->whereHas('model', static function ($query): void {
                    $query->whereNull('eol_date')
                        ->orWhere('eol_date', '>', CarbonImmutable::today()->toDateString());
                })
                ->orderBy('priority')
                ->first();

            return $target?->model instanceof LlmModel ? $target->model : false;
        }

        return LlmModel::query()
            ->where('is_active', true)
            ->where('vendor', $providerCode)
            ->where(static function ($query): void {
                $query->whereNull('eol_date')
                    ->orWhere('eol_date', '>', CarbonImmutable::today()->toDateString());
            })
            ->orderBy('sort_order')
            ->orderBy('id')
            ->first();
    }
}
