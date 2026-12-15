<?php

declare(strict_types=1);

namespace App\Support\Config;

use InvalidArgumentException;

/** @phpstan-type Account array{provider: string, key_env: string, local_router: bool} */
final class LlmAccountManifest
{
    /**
     * @return array{accounts: array<string, Account>, estimate_models: array<string, list<string>>}
     */
    public static function read(string $path): array
    {
        $json = file_get_contents($path);
        $data = json_decode($json === false ? '' : $json, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['accounts'] ?? null) || ! array_is_list($data['accounts'])
            || ! is_array($data['estimate_models'] ?? null)) {
            throw new InvalidArgumentException('В списке LLM требуются accounts и estimate_models.');
        }

        $accounts = [];
        foreach ($data['accounts'] as $entry) {
            if (! is_array($entry)) {
                throw new InvalidArgumentException('В accounts требуется список объектов.');
            }
            $provider = $entry['provider'] ?? null;
            $var = $entry['key_env'] ?? null;
            $local = $entry['local_router'] ?? false;
            if (array_diff(array_keys($entry), ['provider', 'key_env', 'local_router']) !== []
                || ! is_string($provider) || ! preg_match('/^[a-z][a-z0-9_]{0,39}$/D', $provider)
                || ! is_string($var) || ! preg_match('/^'.strtoupper($provider).'(?:_[A-Z0-9]+)*_API_KEY$/D', $var)
                || strlen($var) > 80 || ! is_bool($local)) {
                throw new InvalidArgumentException('LLM-аккаунту нужны код провайдера и имя его переменной *_API_KEY.');
            }
            $alias = strtolower(substr($var, 0, -strlen('_API_KEY')));
            if (in_array($alias, ['openai_admin', 'agenthub_default', 'agenthub_webhook_secret', 'primary'], true)
                || ($alias === 'openai_compatible' && $provider !== $alias)) {
                throw new InvalidArgumentException('Это имя ключа уже используется другим подключением.');
            }
            if (isset($accounts[$alias])) {
                throw new InvalidArgumentException('Повторяющаяся ссылка на ключ в списке LLM.');
            }
            $accounts[$alias] = ['provider' => $provider, 'key_env' => $var, 'local_router' => $local];
        }

        $estimateModels = $data['estimate_models'];
        $purposes = ['screening', 'discovery', 'column_mapper', 'extraction', 'rows', 'attached_full', 'repair'];
        if (array_diff($purposes, array_keys($estimateModels)) !== []
            || array_diff(array_keys($estimateModels), $purposes) !== []) {
            throw new InvalidArgumentException('Укажите список моделей для каждой стадии разбора смет.');
        }
        $modelsByPurpose = [];
        foreach ($purposes as $purpose) {
            $models = $estimateModels[$purpose] ?? null;
            if (! is_array($models) || ! array_is_list($models) || array_filter($models, 'is_string') !== $models) {
                throw new InvalidArgumentException('В estimate_models требуются списки идентификаторов моделей.');
            }
            $modelsByPurpose[$purpose] = $models;
        }

        return ['accounts' => $accounts, 'estimate_models' => $modelsByPurpose];
    }
}
