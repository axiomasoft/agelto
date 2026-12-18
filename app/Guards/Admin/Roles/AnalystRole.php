<?php

declare(strict_types=1);

namespace App\Guards\Admin\Roles;

use App\Guards\Admin\Permissions\Organization\OrganizationPermission;
use App\Guards\Admin\Permissions\Procurement\AnalysisPermission;
use App\Guards\Admin\Permissions\Procurement\DocumentPermission;
use App\Guards\Admin\Permissions\Procurement\EstimatePermission;
use App\Guards\Admin\Permissions\Procurement\FixturePermission;
use App\Guards\Admin\Permissions\Procurement\ProcessControlPermission;
use App\Guards\Admin\Permissions\Procurement\ProcessRunPermission;
use App\Guards\Admin\Permissions\Procurement\ProcurementPermission;
use App\Guards\Admin\Permissions\Procurement\PromptSuggestionPermission;
use AzGuard\Roles\BaseRole;
use Override;
use UnitEnum;

/**
 * Аналитик читает продуктовые реестры закупок, прогонов, AI-анализов, эталонов и смет.
 * Права на операторскую конфигурацию и управление доступом ему не выдаются.
 */
final class AnalystRole extends BaseRole
{
    #[Override]
    public function key(): string
    {
        return 'analyst';
    }

    #[Override]
    public function label(): string
    {
        return 'Аналитик';
    }

    #[Override]
    public function level(): int
    {
        return 10;
    }

    /** @return list<UnitEnum> */
    #[Override]
    public function permissions(): array
    {
        return [
            ProcurementPermission::ViewAny,
            ProcurementPermission::View,
            OrganizationPermission::ViewAny,
            OrganizationPermission::View,
            DocumentPermission::ViewAny,
            DocumentPermission::View,
            ProcessRunPermission::ViewAny,
            ProcessRunPermission::View,
            AnalysisPermission::ViewAny,
            AnalysisPermission::View,
            FixturePermission::ViewAny,
            FixturePermission::View,
            // Очередь предложений по промтам: аналитик читает очередь, решает — владелец.
            PromptSuggestionPermission::ViewAny,
            PromptSuggestionPermission::View,
            // Сметы доступны аналитику для чтения вместе с пометками неопределённости.
            EstimatePermission::ViewAny,
            EstimatePermission::View,
            EstimatePermission::ViewNotes,
            ProcessControlPermission::DashboardPageView,
            ProcessControlPermission::FinalPromptPageView,
            ProcessControlPermission::LlmSpendChartWidgetView,
            ProcessControlPermission::WeeklyEstimates,
            ProcessControlPermission::WeeklyProcurements,
            ProcessControlPermission::EstimateValidationChart,
        ];
    }
}
