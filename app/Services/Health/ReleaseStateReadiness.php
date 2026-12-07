<?php

declare(strict_types=1);

namespace App\Services\Health;

use App\Models\Llm\LlmModel;
use App\Models\Llm\LlmRoutingPolicy;
use App\Models\Llm\Prompt;
use App\Models\Llm\Provider;
use App\Models\Procurement\Crawler\Crawler;
use App\Models\Procurement\Platform\Okpd2Node;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Platform\Registry;
use App\Models\Procurement\Platform\StatusMapping;
use App\Models\User;
use App\Services\Llm\PromptCanonSynchronizer;

final readonly class ReleaseStateReadiness
{
    public function __construct(private PromptCanonSynchronizer $promptCanon) {}

    public function baseDataIsReady(): bool
    {
        $eis = Platform::query()->where('code', 'eis')->first();
        $registry = $eis instanceof Platform
            ? Registry::query()->where('platform_id', $eis->id)->where('code', 'fz44')->first()
            : null;
        $gemini = Provider::query()->where('code', 'gemini')->where('is_active', true)->first();
        $openai = Provider::query()->where('code', 'openai')->where('is_active', true)->first();

        return Platform::query()->where('code', Platform::TRAINING_CODE)->exists()
            && $eis instanceof Platform
            && $registry instanceof Registry
            && Okpd2Node::query()->where('platform_id', $eis->id)->exists()
            && Crawler::query()->where('registry_id', $registry->id)->whereIn('name', [
                'ЕИС 44-ФЗ — архив 2025 (завершённые)',
                'ЕИС 44-ФЗ — архив 2026 (завершённые)',
                'ЕИС 44-ФЗ — свежий поток',
            ])->count() === 3
            && StatusMapping::query()->where('registry_id', $registry->id)->count() === 5
            && $gemini instanceof Provider
            && $openai instanceof Provider
            && LlmModel::query()->count() >= 7
            && LlmModel::query()->where('is_active', true)->exists()
            && LlmRoutingPolicy::query()->count() >= 24
            && LlmRoutingPolicy::query()->where('is_active', true)->exists()
            && Prompt::query()->where('is_active', true)->where('is_protected', true)->exists()
            && $this->promptCanon->drift() === [];
    }

    public function initialAdminIsReady(): bool
    {
        return $this->initialAdmin()?->isSuperAdmin() ?? false;
    }

    public function initialAdmin(): ?User
    {
        $email = config(key: 'cms.admin_email');

        if (! is_string($email) || trim($email) === '') {
            return null;
        }

        return User::query()
            ->where('email', mb_strtolower(trim($email)))
            ->first();
    }
}
