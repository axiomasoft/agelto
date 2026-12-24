<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai\Evaluation;

enum EvalSplit: string
{
    case Tune = 'tune';
    case Holdout = 'holdout';
    case All = 'all';
}
