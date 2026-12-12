<?php

declare(strict_types=1);

use App\Dto\Procurement\Details\ProtocolData;
use App\Dto\Procurement\Details\SupplierResultsData;
use App\Enums\Procurement\ProtocolType;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Procurement;
use App\Models\Procurement\Protocol;
use App\Services\Procurement\Detail\SupplierResultsProcessor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

test('SupplierResultsProcessor связывает протокол с версией документа по номеру протокола', function (): void {
    $procurement = Procurement::factory()->create();

    $otherDoc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Локальная смета №1.xlsx',
        'kind' => 'смета',
    ]);
    $otherVer = DocumentVersion::factory()->for($otherDoc)->create();
    DB::table('prc_documents')->where('id', $otherDoc->id)->update(['current_version_id' => $otherVer->id]);

    $protocolDoc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Протокол подведения итогов №ПР-2026-42.pdf',
        'kind' => 'протокол',
    ]);
    $protocolVer = DocumentVersion::factory()->for($protocolDoc)->create();
    DB::table('prc_documents')->where('id', $protocolDoc->id)->update(['current_version_id' => $protocolVer->id]);

    app(SupplierResultsProcessor::class)->process($procurement, new SupplierResultsData(
        protocol: new ProtocolData(
            sourceNumber: 'ПР-2026-42',
            type: ProtocolType::Summary->value,
            signedAt: Carbon::parse('2026-08-10 10:00:00', 'UTC'),
            publishedAt: Carbon::parse('2026-08-10 12:00:00', 'UTC'),
        ),
        bids: [],
        award: null,
    ));

    $stored = Protocol::query()->where('procurement_id', $procurement->id)->sole();
    expect($stored->document_version_id)->toBe($protocolVer->id);
});

test('SupplierResultsProcessor не связывает протокол при неоднозначном совпадении документов', function (): void {
    $procurement = Procurement::factory()->create();
    $publishedAt = Carbon::parse('2026-08-11 09:00:00', 'UTC');

    foreach (['Протокол ч.1.pdf', 'Протокол ч.2.pdf'] as $title) {
        $doc = Document::factory()->create([
            'procurement_id' => $procurement->id,
            'platform_id' => $procurement->platform_id,
            'title' => $title,
            'kind' => 'протокол',
        ]);
        $ver = DocumentVersion::factory()->for($doc)->create();
        DB::table('prc_documents')->where('id', $doc->id)->update(['current_version_id' => $ver->id]);
    }

    app(SupplierResultsProcessor::class)->process($procurement, new SupplierResultsData(
        protocol: new ProtocolData(
            sourceNumber: 'БЕЗ-СОВПАДЕНИЯ',
            type: ProtocolType::Summary->value,
            signedAt: $publishedAt,
            publishedAt: $publishedAt,
        ),
        bids: [],
        award: null,
    ));

    $stored = Protocol::query()->where('procurement_id', $procurement->id)->sole();
    expect($stored->document_version_id)->toBeNull();
});
