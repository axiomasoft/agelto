<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Batch;

use App\Enums\Procurement\Ai\Batch\DirectBatchProvider;
use ControLlm\Application\Schema\CanonicalJson;
use InvalidArgumentException;

/**
 * Канонический ключ совместимости запросов для группировки в одну партию DirectBatch.
 */
final readonly class DirectBatchCompatibilityKey
{
    private const string SECRET_KEY_PATTERN = '/^(?:api[_-]?key|secret|password|passwd|authorization|credential|private[_-]?key|access[_-]?token|refresh[_-]?token|client[_-]?secret|x-goog-api-key|x-api-key)$/i';

    public string $hash;

    public string $origin;

    public string $contextJson;

    public function __construct(
        public string $provider,
        public string $accountId,
        public ?string $catalogAccountId,
        public string $model,
        public string $apiVersion,
        string $origin,
        string $contextJson,
        public string $promptFamily,
    ) {
        if (! in_array($provider, [DirectBatchProvider::OpenAi->value, DirectBatchProvider::Gemini->value], true)) {
            throw new InvalidArgumentException('DirectBatch supports only openai and gemini providers.');
        }
        foreach (['accountId' => $accountId, 'model' => $model, 'apiVersion' => $apiVersion, 'origin' => $origin, 'promptFamily' => $promptFamily] as $field => $value) {
            if ($value === '') {
                throw new InvalidArgumentException("Missing DirectBatch compatibility field: {$field}.");
            }
        }
        if ($catalogAccountId !== null && $catalogAccountId === '') {
            throw new InvalidArgumentException('Invalid DirectBatch catalogAccountId.');
        }

        $decoded = CanonicalJson::decodeObject($contextJson);
        $sanitized = self::stripSecrets($decoded);
        $this->origin = rtrim($origin, '/');
        $this->contextJson = CanonicalJson::encode($sanitized);
        $this->hash = CanonicalJson::hash([
            'version' => 1,
            'provider' => $provider,
            'account_id' => $accountId,
            'catalog_account_id' => $catalogAccountId,
            'model' => $model,
            'api_version' => $apiVersion,
            'origin' => $this->origin,
            'context_json' => $this->contextJson,
            'prompt_family' => $promptFamily,
        ]);
    }

    private static function stripSecrets(mixed $value): mixed
    {
        if (is_object($value)) {
            $clean = [];
            foreach (get_object_vars($value) as $key => $item) {
                if (is_string($key) && preg_match(self::SECRET_KEY_PATTERN, $key) === 1) {
                    continue;
                }
                $clean[$key] = self::stripSecrets($item);
            }

            return (object) $clean;
        }

        if (! is_array($value)) {
            return $value;
        }

        $clean = [];
        foreach ($value as $key => $item) {
            if (is_string($key) && preg_match(self::SECRET_KEY_PATTERN, $key) === 1) {
                continue;
            }
            $clean[$key] = self::stripSecrets($item);
        }

        return $clean;
    }
}
