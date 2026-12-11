<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Execution;

use ControLlm\Domain\Dto\Cache\ContextCacheAsset;
use ControLlm\Domain\Dto\Cache\ProviderFileAsset;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;

/** Transient evidence; only the stage's normal progress is serialized in the checkpoint. */
final readonly class RecoveredProviderAsset
{
    public function __construct(public VerifiedReceipt $receipt, public ProviderFileAsset|ContextCacheAsset $asset) {}
}
