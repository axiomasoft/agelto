<?php

declare(strict_types=1);

namespace App\Services\Health;

use App\Models\User;
use App\Repositories\Health\ReleaseStateRepository;
use ControLlm\Application\Prompts\PromptCanonSynchronizer;

final readonly class ReleaseStateReadiness
{
    public function __construct(private PromptCanonSynchronizer $promptCanon,
        private ReleaseStateRepository $records = new ReleaseStateRepository,
    ) {}

    public function baseDataIsReady(): bool
    {
        return $this->records->hasBaseData()
            && $this->promptCanon->drift() === [];
    }

    public function initialAdminIsReady(): bool
    {
        return $this->initialAdmin()?->isSuperAdmin() ?? false;
    }

    public function initialAdmin(): ?User
    {
        $email = config(key: 'cms.admin_email');

        if (! is_string($email) || trim($email) === '') {
            return null;
        }

        return $this->records->adminByEmail($email);
    }
}
