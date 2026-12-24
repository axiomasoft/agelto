<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Network;

enum OutboundCallerCode: string
{
    case ReferenceSync = 'reference.sync';
    case NetworkProbe = 'network.probe';
    case AcquisitionDiagnostic = 'acquisition.diagnostic';
    case AcquisitionContractCanary = 'acquisition.contract_canary';
    case NotificationTelegram = 'notification.telegram';
    case LlmAgentHubCatalog = 'llm.agenthub.catalog';
    case LlmAgentHubJob = 'llm.agenthub.job';
    case LlmAgentHubWebhooks = 'llm.agenthub.webhooks';
    case LlmOpenAiCosts = 'llm.openai.costs';
    case EvalStandalone = 'eval.standalone';
    case EvalAgentHubRead = 'eval.agenthub.read';
    case EvalAgentHubUpload = 'eval.agenthub.upload';
    case LlmDirectBatchUpload = 'llm.direct_batch.upload';
    case LlmDirectBatchPoll = 'llm.direct_batch.poll';
    case LlmDirectBatchDownload = 'llm.direct_batch.download';
    case LlmDirectBatchReconcile = 'llm.direct_batch.reconcile';
    case LlmDirectBatchSubmit = 'llm.direct_batch.submit';
    case PlatformReadiness = 'platform.readiness';
    case PlatformCertificateCrl = 'platform.certificate_crl';
}
