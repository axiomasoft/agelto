<?php

declare(strict_types=1);

namespace App\Exceptions\Llm;

/** Выбрасывается при нарушении контракта или FSM-лимитов JSON Schema провайдера. */
final class InvalidSchemaException extends \InvalidArgumentException {}
