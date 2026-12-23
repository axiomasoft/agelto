<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir\Vision;

use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Guards\Admin\Permissions\Procurement\AnalysisPermission;
use App\Guards\Admin\Permissions\Procurement\DocumentPermission;
use App\Guards\Admin\Permissions\Procurement\EstimatePermission;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\User;
use App\Repositories\Procurement\Intelligence\Ir\RegionQueue;
use App\Services\Procurement\Discovery\Execution\Receipt;
use App\Services\Procurement\Intelligence\Contract\PiiRedactor;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use DomainException;
use Illuminate\Support\Facades\Log;

final readonly class RegionProcessor
{
    public function __construct(private DocumentIrProof $proof, private RegionQueue $queue) {}

    /**
     * Plan up to sixteen regions. Only the explicit console worker may claim one per invocation.
     *
     * @param  (callable(RegionReview,string):Receipt)|null  $send
     * @return array<string,int>
     */
    public function run(int $versionId, int $actorId, ?callable $send = null): array
    {
        $actor = User::query()->findOrFail($actorId);
        foreach ([DocumentPermission::ViewAny, DocumentPermission::View, AnalysisPermission::Create, AnalysisPermission::View, EstimatePermission::View] as $permission) {
            if (! $actor->hasPermission($permission, panelId: 'admin')) {
                throw new DomainException('region_access_denied');
            }
        }
        $version = DocumentVersion::query()->findOrFail($versionId);
        $ir = $this->proof->verifiedEnvelope($versionId, $version->content_hash) ?? throw new DomainException('region_ir_unverified');
        $digest = hash('sha256', $ir->toCanonicalJson());
        $regions = RegionReview::pending($ir, $versionId, $version->content_hash, $this->queue->accepted($versionId, $digest));
        $counts = ['planned' => count($regions), 'queued' => 0, 'sent' => 0, 'received' => 0, 'unresolved' => 0, 'blocked' => 0];
        $audit = ['actor_id' => $actorId, 'document_version_id' => $versionId];
        foreach ($regions as $region) {
            $state = $this->queue->transition($version, $digest, $region->key, null, 'pending', $audit + [
                'part' => $region->part, 'block' => $region->block, 'bbox' => $region->bbox, 'reason' => $region->reason,
            ]);
            if ($state === 'changed') {
                $counts['queued']++;
            } elseif ($state !== 'pending') {
                $counts['unresolved'] += (int) ($state !== 'received');

                continue;
            }
            if ($send === null || $counts['sent'] > 0 || ! $this->queue->enabled()) {
                continue;
            }
            // RegionReview::pending validates every tuple and the enclosing geometry.
            /** @var array{blocks:array<int,array{text?:mixed}>,geometry:array{words:list<list<int>>}} $part */
            $part = $ir->parts[$region->part];
            $text = $part['blocks'][$region->block]['text'] ?? null;
            if (! is_string($text) || trim($text) === '' || strlen($text) > 4096
                || (new PiiRedactor)->redactPayload(['text' => $text])->piiState !== PiiState::Clean) {
                $counts['blocked']++;

                continue;
            }
            $words = [];
            foreach ($part['geometry']['words'] as $word) {
                if ($word[0] === $region->block) {
                    $words[] = array_slice($word, 1);
                }
            }
            $payload = json_encode(['key' => $region->key, 'bbox' => $region->bbox, 'text' => $text, 'words' => $words], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            if (strlen($payload) > 6144) {
                $counts['blocked']++;

                continue;
            }
            $claim = $this->queue->transition($version, $digest, $region->key, 'pending', 'sending', [
                'sender' => $actorId, 'payload_sha256' => hash('sha256', $payload),
            ]);
            if ($claim !== 'changed') {
                $counts['blocked']++;

                continue;
            }
            $counts['sent']++;
            Log::notice('document.region.sending', $audit + ['key' => $region->key]);
            $receipt = $send($region, $payload);
            if ($receipt->requestKey !== $region->key || ! is_string($receipt->reference) || $receipt->reference === ''
                || $receipt->promptTokens < 0 || $receipt->promptTokens > 12288 || $receipt->completionTokens < 0 || $receipt->completionTokens > 2048) {
                throw new DomainException('region_receipt_invalid');
            }
            $cells = RegionResponse::anchor($region->validate($receipt->body), $text, $words);
            if ($this->proof->verifiedEnvelope($versionId, $version->content_hash) != $ir) {
                throw new DomainException('region_ir_unverified');
            }
            if ($this->queue->transition($version, $digest, $region->key, 'sending', 'received', [
                'reference_sha256' => hash('sha256', $receipt->reference), 'response_sha256' => hash('sha256', $receipt->body),
                'input_tokens' => $receipt->promptTokens, 'output_tokens' => $receipt->completionTokens, 'candidates' => $cells,
            ]) === 'changed') {
                $counts['received']++;
            }
        }
        Log::notice('document.region.checked', $audit + $counts);

        return $counts;
    }
}
