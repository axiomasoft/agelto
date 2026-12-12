<?php

declare(strict_types=1);

namespace App\Services\Procurement\Contracts;

use App\Enums\Procurement\Process\Core\StageCode;
use App\Services\Procurement\Process\Contracts\StageHandler;
use App\Services\Procurement\Process\Contracts\StageResultRepository;
use Closure;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\TaskSnapshot;

/** Подключение к стадиям Process Core без прямой постановки заданий анализатором. */
interface SupportsAnalysisPipeline extends DocumentAnalyzer
{
    /** @param Closure(string):PromptSnapshot $prompt
     * @return list<TaskSnapshot> */
    public function tasks(Closure $prompt): array;

    public function usesWindowPlan(): bool;

    public function handler(StageCode $stage): StageHandler;

    public function results(StageCode $stage): StageResultRepository;
}
