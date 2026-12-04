<?php

declare(strict_types=1);

use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Exceptions\Procurement\Process\DependencyUnavailable;
use App\Services\Procurement\Acquisition\Orchestration\AcquisitionArtifacts;
use Illuminate\Support\Facades\Storage;

pest()->group('acquisition-operations');

test('rejected input evidence is stored once under its content hash', function (): void {
    Storage::fake('s3');
    $artifacts = app(AcquisitionArtifacts::class);

    $first = $artifacts->rejectedInput('{"reason":"invalid_identifier"}');
    $again = $artifacts->rejectedInput('{"reason":"invalid_identifier"}');

    expect($again->key)->toBe($first->key)
        ->and(Storage::disk('s3')->get($first->key))->toBe('{"reason":"invalid_identifier"}');
});

test('rejected input evidence storage failure is a storage dependency, not a handler fault', function (): void {
    $disk = Mockery::mock();
    $disk->shouldReceive('exists')->once()->andReturnFalse();
    $disk->shouldReceive('put')->once()->andReturnFalse();
    Storage::shouldReceive('disk')->once()->with('s3')->andReturn($disk);

    try {
        app(AcquisitionArtifacts::class)->rejectedInput('{"reason":"invalid_identifier"}');
        $this->fail('A failed evidence write must not return an artifact.');
    } catch (DependencyUnavailable $failure) {
        // WorkRunner defers only known dependencies; 'raw_artifact_storage' would spend the fault budget.
        expect($failure->dependency)->toBe(Dependency::Storage)
            ->and($failure->getPrevious())->toBeInstanceOf(DependencyUnavailable::class);
    }
});
