<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Document\Download;

use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Platform\Identity\SourceIdentity;

final readonly class DocumentReference
{
    public function __construct(public SourceIdentity $procurement, public string $externalId, public string $title, public SafeUrl $url, public SourceDocumentKey $sourceKey, public ?\DateTimeImmutable $expiresAt = null, public ?string $kind = null)
    {
        if ($externalId === '' || strlen($externalId) > 512 || $title === '') {
            throw new \InvalidArgumentException('Invalid document reference.');
        }
    }
}
