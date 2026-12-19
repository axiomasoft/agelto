<?php

declare(strict_types=1);

namespace App\Guards\Admin\Permissions\Procurement;

use AzGuard\Permissions\RequiresGrant;

/**
 * Typed-команды Process-ядра (observability#s04): каждое право соответствует одному operator action.
 * RetryHandlerFault намеренно не выдаётся OperatorRole — свежий budget для дефектного handler
 * остаётся решением суперадмина.
 */
#[RequiresGrant]
enum ProcessControlPermission: string
{
    case ViewAny = 'process_control.view_any';
    case View = 'process_control.view';
    case PauseScope = 'process_control.pause_scope';
    case ResumeScope = 'process_control.resume_scope';
    case ValidateAdapter = 'process_control.validate_adapter';
    case LaunchRun = 'process_control.launch_run';
    case ReleaseReviewedListing = 'process_control.release_reviewed_listing';
    case ReleaseReviewedWork = 'process_control.release_reviewed_work';
    case CancelWork = 'process_control.cancel_work';
    case CancelRun = 'process_control.cancel_run';
    case RetryHandlerFault = 'process_control.retry_handler_fault';
    case RetryFailedItem = 'process_control.retry_failed_item';
    case AcknowledgeIncident = 'process_control.acknowledge_incident';
    case DashboardPageView = 'pages.dashboard';
    case OpsIncidentsPageView = 'pages.process_control';
    case EstimatePipelineControlPageView = 'pages.estimate-pipeline-control';
    case FinalPromptPageView = 'pages.final-prompt';
    case NetworkRouteProfilesPageView = 'pages.network-route-profiles';
    case CleanupPageView = 'pages.cleanup';
    case PipelineSettingsPageView = 'pages.pipeline-settings';
    case PromptCompositionPageView = 'pages.prompt-composition';
    case AzGuardPanelsPageView = 'pages.azguard-panels';
    case AzGuardDoctorPageView = 'pages.azguard-doctor';
    case WeeklyProcurements = 'widgets.weekly-procurements';
    case WeeklyEstimates = 'widgets.weekly-estimates';
    case EstimateValidationChart = 'widgets.estimate-validation-chart';
    case LlmSpendChartWidgetView = 'widgets.llm-spend-chart-widget';
}
