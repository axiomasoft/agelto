<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Batch;

final readonly class DirectBatchError
{
    private function __construct(public string $value) {}

    public static function authorityGap(string $reason): self
    {
        return new self('direct_batch_work_authority_gap:'.$reason);
    }

    public static function rejected(string $reason): self
    {
        return new self('direct_batch_admission_rejected:'.$reason);
    }

    public static function prefixFailure(string $reason): self
    {
        return new self('direct_batch_prefix_failure:'.$reason);
    }

    public static function upload(string $suffix): self
    {
        return new self('upload_'.$suffix);
    }

    public static function submit(string $suffix): self
    {
        return new self('submit_'.$suffix);
    }

    public static function poll(string $suffix): self
    {
        return new self('poll_'.$suffix);
    }

    public static function reconcile(string $suffix): self
    {
        return new self('reconcile_'.$suffix);
    }

    public static function download(string $suffix): self
    {
        return new self('download_'.$suffix);
    }
}
