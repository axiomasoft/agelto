<?php

declare(strict_types=1);

namespace App\Actions\Procurement\Estimate;

use App\Guards\Admin\Permissions\Procurement\ProcessControlPermission;
use App\Models\User;
use App\Services\Procurement\Process\Policy\ProcessLaneSettingsSynchronizer;
use App\Settings\PipelineConcurrencySettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final readonly class TogglePipelineAutomationAction
{
    public function setAutoAnalysis(User $actor, bool $enabled): bool
    {
        $requiredPermission = $enabled
            ? ProcessControlPermission::ResumeScope
            : ProcessControlPermission::PauseScope;

        if (! $actor->hasPermission($requiredPermission, panelId: 'admin')) {
            throw new AuthorizationException($enabled
                ? 'Недостаточно прав для возобновления автоматизации конвейера.'
                : 'Недостаточно прав для постановки автоматизации конвейера на паузу.');
        }

        return DB::transaction(static function () use ($enabled): bool {
            ProcessLaneSettingsSynchronizer::acquireTransactionLock();
            $settings = app(PipelineConcurrencySettings::class);
            if ($settings->auto_analysis_enabled !== $enabled) {
                $settings->auto_analysis_enabled = $enabled;
                $settings->save();
            }

            return $settings->auto_analysis_enabled;
        });
    }
}
