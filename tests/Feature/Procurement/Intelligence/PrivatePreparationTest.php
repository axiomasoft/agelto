<?php

declare(strict_types=1);

use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Intelligence\Ir\PrivatePreparation;
use App\Repositories\Procurement\Intelligence\Search\IntelTakedownRepository;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;
use App\Services\Procurement\Intelligence\Ir\DocumentIrStore;
use App\Services\Procurement\Intelligence\Ir\LocalDocumentReview;
use App\Services\Procurement\Intelligence\Ir\PreparedIrBytes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\RefreshesIntelDatabase;
use Tests\Support\WithoutTestTransaction;

uses(WithoutTestTransaction::class, RefreshesIntelDatabase::class);

test('закрытый текст переживает повтор без разрешения на удаление и выдачу исходных значений', function (): void {
    config(['intel.ir.enabled' => true, 'intel.ir.private_preparations' => false]);
    Http::preventStrayRequests();
    $v = DocumentVersion::factory()->create();
    $sha = $v->content_hash;
    $text = "[page:1]\nСправки: private@example.org\n".str_repeat("Заказ оборудования.\n", 8600);
    $ir = (new DocumentIrBuilder)->build(RepresentationKind::Text, $text, 'txt');
    $hash = hash('sha256', $text);
    $proof = app(DocumentIrProof::class);
    $review = app(LocalDocumentReview::class);
    $table = DB::connection('intel')->table('intel_private_preparations');
    expect($ir->piiState)->toBe(PiiState::Redacted)
        ->and($ir->toCanonicalJson())->not->toContain('private@example.org')
        ->and(PrivatePreparation::forEnvelope($sha, $ir))->toBeNull()
        ->and($proof->publish($v->id, $sha, $hash, $ir, $text))->toBeFalse()
        ->and($table->count())->toBe(0);
    config(['intel.ir.private_preparations' => true]);
    $private = PrivatePreparation::forEnvelope($sha, $ir);
    expect(fn () => $private->persist('wrong'))->toThrow(RuntimeException::class);
    foreach ([1, 2] as $i) {
        expect($proof->publish($v->id, $sha, $hash, $ir, $text))->toBeFalse()
            ->and($table->count())->toBe(2)
            ->and($private->read())->toBe($text)
            ->and($proof->recover($v->id, $sha, $hash))->toBeNull()
            ->and(PreparedIrBytes::restore($ir, $hash))->toBeNull()
            ->and($review->stored($v->id, $sha)['status'])->toBe('private_review');
    }
    $cipher = $table->orderBy('ordinal')->pluck('ciphertext')->all();
    expect(implode('', $cipher))->not->toContain('private@example.org');
    $second = (clone $table)->where('ordinal', 1);
    $second->update(['ciphertext' => $cipher[0]]);
    expect(fn () => $review->stored($v->id, $sha))->toThrow(RuntimeException::class)
        ->and(fn () => $private->persist($text))->toThrow(RuntimeException::class);
    $second->update(['ciphertext' => $cipher[1]]);
    config(['intel.ir.private_preparations' => false]);
    expect($private->read())->toBeNull()
        ->and(fn () => $review->stored($v->id, $sha))->toThrow(RuntimeException::class);
    config(['intel.ir.private_preparations' => true]);
    app(IntelTakedownRepository::class)->recordTakedown($v->document->procurement_id, now()->startOfMonth()->toDateString());
    expect(fn () => $review->stored($v->id, $sha))->toThrow(RuntimeException::class);
    app(DocumentIrStore::class)->redact($sha);
    expect($private->read())->toBeNull()
        ->and($table->count())->toBe(0)
        ->and(fn () => $private->persist($text))->toThrow(RuntimeException::class);
    Http::assertNothingSent();
});
