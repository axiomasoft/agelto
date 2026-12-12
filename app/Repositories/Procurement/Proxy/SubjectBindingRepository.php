<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Proxy;

use Illuminate\Database\Connection;

final readonly class SubjectBindingRepository
{
    public function activeProvider(Connection $db, string $id): bool
    {
        return $db->table('llm_providers')->where('code', $id)->where('is_active', true)->exists();
    }

    public function hasPlatform(Connection $db, string $id): bool
    {
        return $db->table('prc_platforms')->where('id', $id)->exists();
    }

    public function registryPlatform(Connection $db, string $id): mixed
    {
        return $db->table('prc_registries')->where('id', $id)->value('platform_id');
    }

    public function ancestry(Connection $db, string $type, string $id): ?\stdClass
    {
        $table = match ($type) {
            'crawler' => 'prc_crawlers',
            'procurement' => 'prc_procurements',
            default => null,
        };
        if ($table === null) {
            return null;
        }

        return $db->table($table.' as s')->join('prc_registries as r', 'r.id', '=', 's.registry_id')
            ->where('s.id', $id)->first(['r.id', 'r.platform_id']);
    }
}
