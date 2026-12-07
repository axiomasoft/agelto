<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Proxyma\Application\Execution\ProxyResolver;
use Proxyma\Infrastructure\Http\DnsResolver;
use Proxyma\Infrastructure\Security\SecretRedactor;

// Local fixes for the pinned Proxyma release. Verify the upstream sources
// before replacing their class map entries, so a package upgrade is explicit.
(static function (): void {
    $loader = ClassLoader::getRegisteredLoaders()[dirname(__DIR__).'/vendor'] ?? null;
    if ($loader === null) {
        throw new LogicException('The Composer loader is required to load the Proxyma fixes.');
    }

    $fixes = [
        ProxyResolver::class => ['ProxyResolver.php', '7be4d23291bd83679d4a9fc0d68d662391e482bf86b3e32fe80aa523c5d0dbe8'],
        DnsResolver::class => ['DnsResolver.php', 'd842af01d39e31dc85d86dc3d262139508715537d20ef7cdac5555daaaee86c0'],
        SecretRedactor::class => ['SecretRedactor.php', '75e5c163e872cffcf99094f26c513e28617697da45ff68d8343497bdee667595'],
    ];

    $classMap = [];
    foreach ($fixes as $class => [$file, $expectedHash]) {
        $upstream = $loader->findFile($class);
        if (class_exists($class, false) || $upstream === false || hash_file('sha256', $upstream) !== $expectedHash) {
            throw new LogicException("The installed Proxyma source differs from the expected source for {$class}.");
        }

        $classMap[$class] = __DIR__.'/proxyma/'.$file;
    }

    $loader->addClassMap($classMap);
})();
