<?php

declare(strict_types=1);

namespace App\Guards\Admin\Permissions\Llm;

use App\Models\Llm\ParsingDictionary;
use AzGuard\Permissions\RequiresGrant;
use AzGuard\Permissions\Resource;

#[RequiresGrant]
#[Resource(model: ParsingDictionary::class)]
enum ParsingDictionaryPermission: string
{
    case ViewAny = 'parsing_dictionary.view_any';
    case View = 'parsing_dictionary.view';
    case Create = 'parsing_dictionary.create';
    case Update = 'parsing_dictionary.update';
    case Delete = 'parsing_dictionary.delete';
    case Restore = 'parsing_dictionary.restore';
    case ForceDelete = 'parsing_dictionary.force_delete';
    case Replicate = 'parsing_dictionary.replicate';
    case Reorder = 'parsing_dictionary.reorder';
}
