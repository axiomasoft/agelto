<?php

declare(strict_types=1);

use App\Models\Procurement\Crawler\Crawler;
use Database\Seeders\Platforms\Eis\EisCrawlerProfileSeeder;
use Database\Seeders\Platforms\Eis\EisPlatformSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\LazyLoadingViolationException;

test('outside production a relation lazily loaded across a collection fails loudly', function (): void {
    $this->seed(EisPlatformSeeder::class);
    $this->seed(EisCrawlerProfileSeeder::class);

    expect(Model::preventsLazyLoading())->toBeTrue();

    $profiles = Crawler::query()->orderBy('id')->get();
    expect($profiles->count())->toBeGreaterThan(1)
        ->and(fn () => $profiles->first()?->registry)->toThrow(LazyLoadingViolationException::class);

    $eager = Crawler::query()->with('registry')->orderBy('id')->get();
    expect($eager->first()?->registry?->code)->toBe('fz44');
});
