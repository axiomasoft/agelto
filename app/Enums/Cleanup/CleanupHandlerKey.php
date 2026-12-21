<?php

declare(strict_types=1);

namespace App\Enums\Cleanup;

enum CleanupHandlerKey: string
{
    case ProcessOutbox = 'process.outbox';
    case AnalysisStates = 'analysis.states';
    case AnalysisDrift = 'analysis.drift';
    case DocumentsBlobs = 'documents.blobs';
    case DocumentsRepresentations = 'documents.representations';
    case DocumentsNonEstimates = 'documents.non_estimates';
    case DocumentsTemporary = 'documents.temporary';
    case ProcessTransitions = 'process.transitions';
    case ProcessRaw = 'process.raw';
    case ProcessStaged = 'process.staged';
    case AnalysisDiagnostics = 'analysis.diagnostics';
    case ProxymaRetention = 'proxyma.retention';
    case LlmCaches = 'llm.caches';
    case OperationalAdmissionGroups = 'operational.admission_groups';
    case OperationalStorageReservations = 'operational.storage_reservations';
    case OperationalBrowseHubTasks = 'operational.bh_tasks';
    case OperationalDetailSnapshots = 'operational.detail_snapshots';
    case OperationalProcessWork = 'operational.process_work';
    case OperationalOperationIntents = 'operational.operation_intents';
}
