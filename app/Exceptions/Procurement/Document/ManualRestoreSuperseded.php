<?php

declare(strict_types=1);

namespace App\Exceptions\Procurement\Document;

use App\Exceptions\Procurement\Process\ExecutionInterrupted;

final class ManualRestoreSuperseded extends ExecutionInterrupted {}
