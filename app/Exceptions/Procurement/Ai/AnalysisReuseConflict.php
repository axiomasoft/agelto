<?php

declare(strict_types=1);

namespace App\Exceptions\Procurement\Ai;

/** Откатить копию и заново выбрать источник в следующем проходе планировщика. */
final class AnalysisReuseConflict extends \RuntimeException {}
