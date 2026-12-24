<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai\Batch;

enum DirectBatchDenial: string
{
    case NotFound = 'direct_batch_not_found';
    case InvalidState = 'direct_batch_invalid_state';
    case InputFileMissing = 'direct_batch_input_file_missing';
    case ItemCountMismatch = 'direct_batch_item_count_mismatch';
    case WireFingerprintMismatch = 'direct_batch_wire_fingerprint_mismatch';
    case ItemNotWaiting = 'direct_batch_item_not_waiting';
    case DuplicateWork = 'direct_batch_duplicate_work';
    case ManifestDrift = 'direct_batch_manifest_drift';
    case ClaimRejected = 'direct_batch_claim_rejected';
    case SnapshotMissing = 'direct_batch_snapshot_missing';
    case PrefixMissing = 'direct_batch_prefix_missing';
    case WorkNotActive = 'direct_batch_work_not_active';
    case ScopeDisabled = 'direct_batch_scope_disabled';
    case WorkNotDeferred = 'direct_batch_work_not_deferred';
    case InputDrift = 'direct_batch_input_drift';
    case RequestLinkDrift = 'direct_batch_request_link_drift';
    case ItemStateDrift = 'direct_batch_item_state_drift';
    case FinancialIdentityDrift = 'direct_batch_financial_identity_drift';
    case FinancialClaimDenied = 'direct_batch_financial_claim_denied';
    case RevisionConflict = 'direct_batch_revision_conflict';
    case CancelledBeforeSubmit = 'direct_batch_cancelled_before_submit';
    case Empty = 'direct_batch_empty';
    case PrunedEmpty = 'direct_batch_pruned_empty';
    case ManifestInvalid = 'direct_batch_manifest_invalid';
    case WireInvalid = 'direct_batch_wire_invalid';
    case NotCollecting = 'direct_batch_not_collecting';
    case ItemLimitReached = 'direct_batch_item_limit_reached';
}
