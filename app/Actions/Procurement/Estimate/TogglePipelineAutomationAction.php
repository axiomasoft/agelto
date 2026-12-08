<?php

declare(strict_types=1);

namespace App\Actions\Procurement\Estimate;

use App\Guards\Admin\Permissions\ProcessControlPermission;
use App\Models\User;
use App\Settings\PipelineConcurrencySettings;
use Illuminate\Auth\Access\AuthorizationException;

final readonly class TogglePipelineAutomationAction
{
    public function setAutoDownload(User $actor, bool $enabled): bool
    {
        return $this->setFlag($actor, 'auto_download_enabled', $enabled);
    }

    public function setAutoAnalysis(User $actor, bool $enabled): bool
    {
        return $this->setFlag($actor, 'auto_analysis_enabled', $enabled);
    }

    /**
     * @param  'auto_download_enabled'|'auto_analysis_enabled'  $property
     */
    private function setFlag(User $actor, string $property, bool $desiredEnabled): bool
    {
        $settings = app(PipelineConcurrencySettings::class);
        $current = (bool) $settings->{$property};

        $requiredPermission = $desiredEnabled
            ? ProcessControlPermission::ResumeScope
            : ProcessControlPermission::PauseScope;

        if (! $actor->hasPermission($requiredPermission, panelId: 'admin')) {
            throw new AuthorizationException($desiredEnabled
                ? 'Недостаточно прав для возобновления автоматизации конвейера.'
                : 'Недостаточно прав для постановки автоматизации конвейера на паузу.');
        }

        if ($current !== $desiredEnabled) {
            $settings->{$property} = $desiredEnabled;
            $settings->save();
        }

        return (bool) $settings->{$property};
    }
}
