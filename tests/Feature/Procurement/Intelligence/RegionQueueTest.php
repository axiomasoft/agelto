<?php

declare(strict_types=1);

use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Governance\ControlMode;
use App\Guards\Admin\Permissions\Procurement\AnalysisPermission;
use App\Guards\Admin\Permissions\Procurement\DocumentPermission;
use App\Guards\Admin\Permissions\Procurement\EstimatePermission;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\User;
use App\Repositories\Procurement\Intelligence\Ir\RegionQueue;
use App\Services\Procurement\Discovery\Execution\Receipt;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Intelligence\Ir\Replay\EstimateIrReplayAdapter;
use App\Services\Procurement\Intelligence\Ir\Replay\IrReplayCandidate;
use App\Services\Procurement\Intelligence\Ir\Vision\AgentHubRegion;
use App\Services\Procurement\Intelligence\Ir\Vision\RegionProcessor;
use App\Services\Procurement\Intelligence\Ir\Vision\RegionReview;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\RefreshesIntelDatabase;
use Tests\Support\WithoutTestTransaction;

uses(WithoutTestTransaction::class, RefreshesIntelDatabase::class);

beforeEach(function (): void {
    config(['intel.ir.enabled' => true, 'intel.ir.storage' => 'inline_zstd', 'intel.ir.region_calls_per_version' => 1]);
    Http::preventStrayRequests();
    DB::connection()->setTransactionManager(app('db.transactions'));
    $this->actor = User::factory()->create();
    foreach ([DocumentPermission::ViewAny, DocumentPermission::View, AnalysisPermission::Create, AnalysisPermission::View, EstimatePermission::View] as $permission) {
        $this->actor->grantPermission($permission);
    }
    $version = DocumentVersion::factory()->create();
    $this->version = $version;
    $text = "[page:1]\n1 | Плитка | 1 250,00\n";
    $ir = (new DocumentIrBuilder)->build(RepresentationKind::Text, $text, 'pdf', meta: [
        'page_geometry' => [['page' => 1, 'width' => 500, 'height' => 500, 'rotation' => 90, 'source' => 'ocr',
            'words' => [[0, 1, 10, 10, 20, 22], [strlen($text) - strlen("[page:1]\n") - 9, 8, 100, 10, 230, 22]], 'unmapped' => 0]],
    ]);
    $this->digest = hash('sha256', $ir->toCanonicalJson());
    expect(app(DocumentIrProof::class)->publish($version->id, $version->content_hash, hash('sha256', $text), $ir))->toBeTrue();
    ExecutionFixtures::ensureWorkScopes(StageCode::Screening, 'manual');
    ExecutionFixtures::ensureWorkScopes(StageCode::Extraction, 'manual');
});

test('пауза сохраняет область, повторная доставка принимает одну квитанцию без публикации', function (): void {
    $id = $this->version->id;
    $actor = $this->actor->id;
    $this->artisan('intel:ir:regions', ['version' => $id, '--user' => $actor])->expectsOutputToContain('"queued":1')->assertSuccessful();
    $this->artisan('intel:ir:regions', ['version' => $id, '--user' => $actor, '--send' => true])->assertFailed();
    expect(AgentHubRegion::task()->schema->hash)->toHaveLength(64);
    $processor = app(RegionProcessor::class);
    $sent = 0;
    $send = static function (RegionReview $region, string $payload) use (&$sent, $processor, $id, $actor): Receipt {
        $sent++;
        expect(json_decode($payload, true)['text'])->toContain('Плитка')
            ->and($processor->run($id, $actor, fn () => throw new LogicException)['unresolved'])->toBe(1);
        $body = json_encode(['key' => $region->key, 'cells' => [['column' => 1, 'bbox' => [100, 10, 230, 22], 'raw' => '1 250,00', 'decimal' => '1250.00']]]);

        return new Receipt($region->key, $body, 100, 80, 'fixture');
    };
    ExecutionFixtures::setMode('documents', ControlMode::Paused);
    expect($processor->run($id, $actor, $send)['sent'])->toBe(0);
    ExecutionFixtures::setMode('documents', ControlMode::Enabled);
    expect($processor->run($id, $actor, $send)['received'])->toBe(1)
        ->and($processor->run($id, $actor, $send)['planned'])->toBe(0)
        ->and(app(RegionQueue::class)->accepted($id, $this->digest))->toHaveCount(1)
        ->and($sent)->toBe(1);
    $sha = $this->version->content_hash;
    $ir = app(DocumentIrProof::class)->verifiedEnvelope($id, $sha);
    $replay = (new EstimateIrReplayAdapter)->replay($ir, new IrReplayCandidate($id, $this->version->document_id, null, $sha), true);
    expect($replay->metrics)->toMatchArray(['received_regions' => 1, 'pending_regions' => 0]);
    Http::assertNothingSent();
});

test('лимит версии учитывает другие области и не освобождается при потере ответа', function (): void {
    $queue = app(RegionQueue::class);
    $v = $this->version;
    $other = hash('sha256', 'another region');
    $dispatch = fn () => app(RegionProcessor::class)->run($v->id, $this->actor->id, fn () => throw new LogicException);
    foreach ([0, 17] as $invalid) {
        config(['intel.ir.region_calls_per_version' => $invalid]);
        expect($dispatch()['blocked'])->toBe(1);
    }
    config(['intel.ir.region_calls_per_version' => 2]);
    expect($queue->transition($v, $this->digest, $other, null, 'pending', []))->toBe('changed')
        ->and($queue->transition($v, $this->digest, $other, 'pending', 'sending', []))->toBe('changed')
        ->and($dispatch()['blocked'])->toBe(1)
        ->and($queue->transition($v, $this->digest, $other, 'sending', 'received', []))->toBe('changed');
    config(['intel.ir.region_calls_per_version' => 1]);
    expect($dispatch()['blocked'])->toBe(1);
    Http::assertNothingSent();
});

test('отзыв права, неопределённый ответ, перерасход и потеря владельца блокируют повтор', function (string $fault): void {
    $id = $this->version->id;
    $actor = $this->actor;
    $processor = app(RegionProcessor::class);
    $actor->revokePermission(AnalysisPermission::Create);
    expect(fn () => $processor->run($id, $actor->id))->toThrow(DomainException::class, 'region_access_denied');
    $actor->grantPermission(AnalysisPermission::Create);
    $send = fn (RegionReview $r) => match ($fault) {
        'network' => throw new DomainException('timeout'),
        'context' => new Receipt($r->key, '{}', 100, 2049, 'fixture'),
        'foreign' => new Receipt(str_repeat('a', 64), '{}', 100, 50, 'fixture'),
    };
    expect(fn () => $processor->run($id, $actor->id, $send))->toThrow(DomainException::class)
        ->and($processor->run($id, $actor->id, fn () => throw new LogicException)['unresolved'])->toBe(1)
        ->and(app(RegionQueue::class)->accepted($id, $this->digest))->toBe([]);
    DocumentVersion::factory()->create(['document_id' => $this->version->document_id]);
    expect(fn () => $processor->run($id, $actor->id))->toThrow(DomainException::class, 'region_source_changed');
    Http::assertNothingSent();
})->with(['network', 'context', 'foreign']);

test('квитанция не подтверждает выдуманное число, чужой прямоугольник или пустой ответ', function (?string $raw, ?string $value, array $box): void {
    $send = static fn (RegionReview $region): Receipt => new Receipt($region->key,
        json_encode(['key' => $region->key, 'cells' => [['column' => 1, 'bbox' => $box, 'raw' => $raw, 'decimal' => $value]]]),
        100, 20, 'fixture');
    $id = $this->version->id;
    $run = fn () => app(RegionProcessor::class)->run($id, $this->actor->id, $send);
    expect($run)->toThrow(UnexpectedValueException::class)
        ->and($run()['unresolved'])->toBe(1)
        ->and(app(RegionQueue::class)->accepted($id, $this->digest))->toBe([]);
    Http::assertNothingSent();
})->with([
    ['1 250,01', '1250.01', [100, 10, 230, 22]],
    ['1 250,00', '1250.00', [10, 10, 20, 22]],
    [null, null, [100, 10, 230, 22]],
]);
