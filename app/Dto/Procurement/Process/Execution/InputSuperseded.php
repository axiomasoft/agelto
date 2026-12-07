<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Process\Execution;

/**
 * Управляющий маркер финализации для работы, чей вход устарел в процессе исполнения
 * (например, смена current_version_id документа во время prepare): fenced supersede без fault budget.
 */
final readonly class InputSuperseded {}
