<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use App\Dto\Procurement\Document\Download\DownloadProgress;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Services\Procurement\Process\Infrastructure\StagePayloadCodec;

/** Closed versioned JSON boundary; no arbitrary class hydration, unknown keys or scalar coercion. */
final readonly class DownloadStageCodec implements StagePayloadCodec
{
    public function stage(): StageCode
    {
        return StageCode::Download;
    }

    public function initialCheckpoint(): StageCheckpoint
    {
        return new DownloadProgress;
    }

    public function encodeCheckpoint(StageCheckpoint $checkpoint): VersionedPayload
    {
        if (! $checkpoint instanceof DownloadProgress) {
            throw new \InvalidArgumentException('Download progress required.');
        }

        $payload = [
            'http_waf_failures' => $checkpoint->httpWafFailures,
            'varnish_empty_retries' => $checkpoint->varnishEmptyRetries,
            'desktop_task_id' => $checkpoint->desktopTaskId,
        ];
        if ($checkpoint->excludedEgressIds !== []) {
            $payload['excluded_egress_ids'] = $checkpoint->excludedEgressIds;
        }
        if ($checkpoint->desktopUploadRetries > 0) {
            $payload['desktop_upload_retries'] = $checkpoint->desktopUploadRetries;
        }
        if ($checkpoint->ignoredFailedDesktopTaskId !== null) {
            $payload['ignored_failed_desktop_task_id'] = $checkpoint->ignoredFailedDesktopTaskId;
        }

        return new VersionedPayload(json_encode($payload, JSON_THROW_ON_ERROR), 1);
    }

    public function decodeCheckpoint(VersionedPayload $payload): StageCheckpoint
    {
        $d = $this->data($payload);
        if ($d === []) {
            return new DownloadProgress;
        }
        $requiredKeys = ['http_waf_failures', 'varnish_empty_retries', 'desktop_task_id'];
        $allowedKeys = [...$requiredKeys, 'excluded_egress_ids', 'desktop_upload_retries', 'ignored_failed_desktop_task_id'];
        if (array_diff($requiredKeys, array_keys($d)) !== [] || array_diff(array_keys($d), $allowedKeys) !== []) {
            throw new \InvalidArgumentException('Unknown download progress.');
        }

        return new DownloadProgress(
            httpWafFailures: $this->integer($d['http_waf_failures']),
            varnishEmptyRetries: $this->integer($d['varnish_empty_retries']),
            desktopTaskId: $this->nullableText($d['desktop_task_id']),
            excludedEgressIds: array_key_exists('excluded_egress_ids', $d) ? $this->textList($d['excluded_egress_ids']) : [],
            desktopUploadRetries: array_key_exists('desktop_upload_retries', $d)
                ? $this->integer($d['desktop_upload_retries'])
                : 0,
            ignoredFailedDesktopTaskId: array_key_exists('ignored_failed_desktop_task_id', $d)
                ? $this->nullableText($d['ignored_failed_desktop_task_id'])
                : null,
        );
    }

    /** @return array<string,mixed> */
    private function data(VersionedPayload $p): array
    {
        if ($p->schemaVersion !== 1 || $p->json === null || strlen($p->json) > 8192 || ! str_starts_with($p->json, '{')) {
            throw new \InvalidArgumentException('Unsupported download schema.');
        }
        $d = json_decode($p->json, true, 8, JSON_THROW_ON_ERROR);
        if (! is_array($d)) {
            throw new \InvalidArgumentException('Download object required.');
        }

        $object = [];
        foreach ($d as $key => $value) {
            if (! is_string($key)) {
                throw new \InvalidArgumentException('Object fields required.');
            }
            $object[$key] = $value;
        }

        return $object;
    }

    private function integer(mixed $v): int
    {
        return is_int($v) ? $v : throw new \InvalidArgumentException('Integer required.');
    }

    private function text(mixed $v): string
    {
        return is_string($v) ? $v : throw new \InvalidArgumentException('Text required.');
    }

    private function nullableText(mixed $v): ?string
    {
        return $v === null ? null : $this->text($v);
    }

    /** @return list<string> */
    private function textList(mixed $v): array
    {
        if (! is_array($v) || ! array_is_list($v)) {
            throw new \InvalidArgumentException('String list required.');
        }
        $list = [];
        foreach ($v as $item) {
            $text = $this->text($item);
            if ($text === '') {
                throw new \InvalidArgumentException('Non-empty string required.');
            }
            $list[] = $text;
        }

        return $list;
    }
}
