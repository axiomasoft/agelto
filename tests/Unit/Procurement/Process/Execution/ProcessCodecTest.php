<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Execution\WorkIdentity;
use App\Dto\Procurement\Process\Inputs\DetailInput;
use App\Dto\Procurement\Process\Inputs\DownloadInput;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\ListingInput;
use App\Dto\Procurement\Process\Inputs\PrepareInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Inputs\StatusRefreshInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\MissingParts;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Services\Procurement\Process\Infrastructure\ProcessPayloadCodec;
use Tests\Support\ProcessCore\ContractFixtures as F;

test('codec сохраняет восемь closed inputs и canonical identity независимо от порядка JSON полей', function (): void {
    $id = F::id();
    $hash = F::hash();
    $cases = [
        [new ListingInput($id, $hash, $hash, 'adapter-1', 1), '{"stage":"listing","crawl_block_id":"01900000-0000-7000-8000-000000000001","filter_hash":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","access_policy_hash":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","adapter_version":"adapter-1","cursor_version":1}'],
        [new DetailInput(12, $id, 1, $hash, $hash, 'adapter-1'), '{"stage":"detail","procurement_id":12,"intent_id":"01900000-0000-7000-8000-000000000001","expected_head_generation":1,"semantic_policy_hash":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","access_policy_hash":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","adapter_version":"adapter-1"}'],
        [new StatusRefreshInput(12, 2, $hash, 'adapter-1'), '{"stage":"status_refresh","procurement_id":12,"cycle_seq":2,"status_policy_hash":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","adapter_version":"adapter-1"}'],
        [new DownloadInput(15, $id, 1, $hash), '{"stage":"download","document_id":15,"acquisition_intent_id":"01900000-0000-7000-8000-000000000001","expected_document_head_generation":1,"access_policy_hash":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"}'],
        [new PrepareInput(16, $hash), '{"stage":"prepare","document_version_id":16,"preparation_recipe_hash":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"}'],
        [new ScreeningInput(16, $hash, $hash), '{"stage":"screening","document_version_id":16,"representation_hash":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","screening_recipe_hash":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"}'],
        [new ExtractionWindowInput($id, 'window:0001', $hash), '{"stage":"extraction","analysis_run_id":"01900000-0000-7000-8000-000000000001","window_key":"window:0001","recipe_hash":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"}'],
        [new PublicationInput($id, $hash, 2), '{"stage":"publication","analysis_run_id":"01900000-0000-7000-8000-000000000001","recipe_hash":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","result_generation":2}'],
    ];
    $codec = new ProcessPayloadCodec;
    $keys = [];
    foreach ($cases as [$input, $golden]) {
        $golden = str_replace('HASH', str_repeat('a', 64), $golden);
        $payload = $codec->encodeInput($input);
        expect($payload->schemaVersion)->toBe(1)->and($payload->json)->toBe($golden)
            ->and($codec->decodeInput($payload))->toEqual($input);
        $reordered = json_encode(array_reverse(json_decode($golden, true, flags: JSON_THROW_ON_ERROR), true), JSON_THROW_ON_ERROR);
        $decoded = $codec->decodeInput(new VersionedPayload($reordered, 1));
        $key = (new WorkIdentity($input))->key()->hex;
        expect((new WorkIdentity($decoded))->key()->hex)->toBe($key)
            ->and($key)->toBe(hash('sha256', 'work-identity:v1:'.$golden));
        $keys[] = $key;
    }
    expect(array_unique($keys))->toHaveCount(8);
    expect((new WorkIdentity(new StatusRefreshInput(12, 3, $hash, 'adapter-1')))->key()->hex)->not->toBe($keys[2]);
});

test('codec отклоняет absent required payload и unsupported schema versions', function (): void {
    $codec = F::codec();
    foreach ([new VersionedPayload(null, null), new VersionedPayload('{}', 2)] as $payload) {
        expect(fn () => $codec->decodeInput($payload))->toThrow(InvalidArgumentException::class);
    }
    expect($codec->decodeCheckpoint(new VersionedPayload(null, null)))->toBeNull()
        ->and($codec->encodeCheckpoint(null))->toEqual(new VersionedPayload(null, null));
    expect(fn () => new VersionedPayload('{}', null))->toThrow(InvalidArgumentException::class);
    expect(fn () => new VersionedPayload(null, 1))->toThrow(InvalidArgumentException::class);
    expect(fn () => new VersionedPayload('{}', 0))->toThrow(InvalidArgumentException::class);
    expect(fn () => $codec->decodeCheckpoint(new VersionedPayload('{}', 2)))->toThrow(InvalidArgumentException::class);
});

test('codec отвергает malformed JSON unknown поля variants и scalar coercion', function (string $json): void {
    expect(fn () => F::codec()->decodeInput(new VersionedPayload($json, 1)))->toThrow(InvalidArgumentException::class);
})->with([
    'malformed' => '{', 'null' => 'null', 'array' => '[]', 'scalar' => 'true',
    'unknown stage' => '{"stage":"status"}',
    'missing field' => '{"stage":"prepare","document_version_id":16}',
    'unknown field' => '{"stage":"prepare","document_version_id":16,"preparation_recipe_hash":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","raw_html":"secret"}',
    'null field' => '{"stage":"prepare","document_version_id":null,"preparation_recipe_hash":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"}',
    'string id' => '{"stage":"prepare","document_version_id":"16","preparation_recipe_hash":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"}',
    'float id' => '{"stage":"prepare","document_version_id":16.0,"preparation_recipe_hash":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"}',
    'zero id' => '{"stage":"prepare","document_version_id":0,"preparation_recipe_hash":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"}',
    'bad hash' => '{"stage":"prepare","document_version_id":16,"preparation_recipe_hash":"bad"}',
]);

test('codec отклоняет неизвестный PHP variant входа', function (): void {
    $input = new class implements WorkInput
    {
        public function stage(): StageCode
        {
            return StageCode::Listing;
        }
    };
    expect(fn () => F::codec()->encodeInput($input))->toThrow(InvalidArgumentException::class);
});

test('value constraints отвергают malformed UUID hash и пустой progress intent', function (): void {
    expect(fn () => new ProcessUuid('not-a-uuid'))->toThrow(InvalidArgumentException::class);
    expect(fn () => new ContentHash(str_repeat('A', 64)))->toThrow(InvalidArgumentException::class);
    expect(fn () => new MissingParts([]))->toThrow(InvalidArgumentException::class);
    expect(fn () => new MissingParts(['page', 'page']))->toThrow(InvalidArgumentException::class);
    expect(fn () => new ListingInput(F::id(), F::hash(), F::hash(), '', 1))->toThrow(InvalidArgumentException::class);
    expect(fn () => new PrepareInput(-1, F::hash()))->toThrow(InvalidArgumentException::class);
});
