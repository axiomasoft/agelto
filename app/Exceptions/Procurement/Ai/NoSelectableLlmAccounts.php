<?php

declare(strict_types=1);

namespace App\Exceptions\Procurement\Ai;

/** The resolver confirmed an account-wide outage independently of document constraints. */
final class NoSelectableLlmAccounts extends \RuntimeException {}
