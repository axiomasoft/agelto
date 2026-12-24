<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Network;

enum RequestProfileCode: string
{
    case ProviderAnalysis = 'provider.analysis';
    case ProviderResponse = 'provider.response';
    case ProviderBatch = 'provider.batch';
    case NetworkProbe = 'network.probe';
    case AgentHubJob = 'agenthub.job';
    case AgentHubCatalog = 'agenthub.catalog';
    case NotificationTelegram = 'notification.telegram';
}
