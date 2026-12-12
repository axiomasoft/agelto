<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Document;

enum RetentionMode: string
{
    case AfterAnalysis = 'after_analysis';
    case Combined = 'combined';
    case AfterProcessing = 'after_processing';
    case AfterClosure = 'after_closure';
}
