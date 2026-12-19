<?php

declare(strict_types=1);

namespace App\Repositories\Health;

use App\Enums\Llm\BuiltinProvider;
use App\Models\Procurement\Crawler\Crawler;
use App\Models\Procurement\Platform\Okpd2Node;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Platform\Registry;
use App\Models\Procurement\Platform\StatusMapping;
use App\Models\User;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use ControLlm\Infrastructure\Eloquent\Prompt;
use ControLlm\Infrastructure\Eloquent\Provider;

final readonly class ReleaseStateRepository
{
    public function hasBaseData(): bool
    {
        $eis = Platform::query()->where('code', 'eis')->first();
        $registry = $eis instanceof Platform
            ? Registry::query()->where('platform_id', $eis->id)->where('code', 'fz44')->first()
            : null;
        $gemini = Provider::query()->where('code', BuiltinProvider::Gemini->value)->first();
        $openai = Provider::query()->where('code', BuiltinProvider::OpenAi->value)->first();

        return Platform::query()->where('code', Platform::TRAINING_CODE)->exists()
            && $eis instanceof Platform
            && $registry instanceof Registry
            && Okpd2Node::query()->where('platform_id', $eis->id)->exists()
            && Crawler::query()->where('registry_id', $registry->id)->whereIn('name', [
                'ЕИС 44-ФЗ — архив 2025 (завершённые)',
                'ЕИС 44-ФЗ — архив 2026 (завершённые)',
                'ЕИС 44-ФЗ — свежий поток',
            ])->count() === 3
            && StatusMapping::query()->where('registry_id', $registry->id)->count() >= 5
            && $gemini instanceof Provider
            && $openai instanceof Provider
            && LlmModel::query()->count() >= 7
            && LlmRoutingPolicy::query()->count() >= 24
            && Prompt::query()->where('is_active', true)->where('is_protected', true)->exists();
    }

    public function adminByEmail(string $email): ?User
    {
        return User::query()
            ->where('email', mb_strtolower(trim($email)))
            ->first();
    }
}
