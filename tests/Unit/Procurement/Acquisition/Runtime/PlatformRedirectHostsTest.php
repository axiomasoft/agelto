<?php

declare(strict_types=1);

use App\Services\Procurement\BrowseHub\PlatformRedirectHosts;
use App\Services\Procurement\SourceTargetValidator;
use BrowseHub\Infrastructure\Eloquent\Task;

test('разрешения перенаправления и проверки ссылки изолированы по площадке', function (): void {
    config(['platforms.alpha.documents_allowed_hosts' => ['shared.test', 'alpha.test'],
        'platforms.beta.documents_allowed_hosts' => ['shared.test', 'beta.test'],
        'documents.allowed_hosts' => ['legacy.test']]);
    $hosts = new PlatformRedirectHosts;
    $task = new Task(['namespace' => 'beta', 'allowed_redirect_hosts' => ['alpha.test']]);
    $source = 'https://shared.test/a';
    expect($hosts->resolveForUrl($source, $task))->toBe(['shared.test', 'beta.test'])
        ->and($hosts->resolveForUrl($source, new Task(['namespace' => 'alpha'])))->toBe(['shared.test', 'alpha.test'])
        ->and($hosts->resolveForUrl($source))->toBe(['shared.test'])
        ->and($hosts->resolveForUrl('https://legacy.test/x', $task))->toBe(['legacy.test']);
    $validator = new SourceTargetValidator('beta');
    $validator->assertDocumentUrl('https://beta.test/x');
    expect(fn () => $validator->assertDocumentUrl('https://alpha.test/x'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $validator->assertDocumentUrl('https://legacy.test/x'))->toThrow(InvalidArgumentException::class);
    config(['platforms.beta.documents_allowed_hosts' => ['shared.test', '*.test']]);
    expect($hosts->resolveForUrl($source, $task))->toBe(['shared.test']);
});
