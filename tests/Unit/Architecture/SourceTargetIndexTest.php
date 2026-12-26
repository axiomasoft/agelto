<?php

declare(strict_types=1);

use App\Dto\Procurement\Network\Control\ProviderTargetDefinitions;
use App\Dto\Procurement\Platform\Definition\IndexesSourceTargets;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinitions;
use Symfony\Component\Finder\Finder;

test('общий индекс целей используют только каталоги площадок и провайдеров', function (): void {
    $owners = [];
    foreach (Finder::create()->files()->in(dirname(__DIR__, 3).'/app')->name('*.php')->contains('IndexesSourceTargets') as $file) {
        $class = 'App\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
        if (class_exists($class) && in_array(IndexesSourceTargets::class, class_uses($class), true)) {
            $owners[] = $class;
        }
    }

    expect($owners)->toEqualCanonicalizing([SourceTargetDefinitions::class, ProviderTargetDefinitions::class]);
});
