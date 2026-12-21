<?php

declare(strict_types=1);

namespace Tests\Support;

use ControLlm\Application\Prompts\PromptCanonReader;
use ControLlm\Contracts\Prompts\PromptScopeRegistry;
use RuntimeException;
use Tests\Support\ProcessCore\PromptWorkspace;

/** Only prompt writers use copies. Seeders in other processes keep reading the immutable canon. */
final class IsolatedPromptCanon
{
    public static function install(): void
    {
        $root = self::root();
        foreach (['ai/prompts', 'estimates/ai/prompts', 'tech_specs/ai/prompts', 'contract_drafts/ai/prompts'] as $directory) {
            $target = $root.'/'.$directory;
            TestFilesystemIsolation::assertNoSymlinks($target);
            if (! is_dir($target) && ! mkdir($target, 0700, true)) {
                throw new RuntimeException('Cannot create a private prompt workspace.');
            }
            PromptWorkspace::refresh(source: resource_path($directory), target: $target);
        }

        app()->instance(PromptCanonReader::class, new PromptCanonReader(app(PromptScopeRegistry::class), $root));
    }

    public static function root(): string
    {
        return sys_get_temp_dir().'/prompt-canon';
    }
}
