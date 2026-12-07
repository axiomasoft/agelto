<?php

declare(strict_types=1);

namespace App\Models\Procurement\Document;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Persistence uses explicit typed repositories; no model mutation API.
 *
 * @property string $disk
 * @property string $object_key
 */
#[Table(name: 'prc_document_blobs')]
final class DocumentBlob extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;
}
