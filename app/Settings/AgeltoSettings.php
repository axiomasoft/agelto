<?php

declare(strict_types=1);

namespace App\Settings;

use App\Services\Procurement\Process\Policy\ProcessLaneSettingsSynchronizer;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelSettings\Settings;

/**
 * Base class for all application settings groups.
 *
 * Executes persistence and downstream synchronizers inside a single DB transaction
 * so validation or lane synchronization failures roll back atomically.
 */
abstract class AgeltoSettings extends Settings
{
    /** @return array<string, list<string>> */
    abstract public static function rules(): array;

    public function save(): self
    {
        $previousOriginalValues = $this->originalValues;

        try {
            return DB::transaction(function (): self {
                ProcessLaneSettingsSynchronizer::acquireTransactionLock();
                parent::save();

                return $this;
            });
        } catch (\Throwable $exception) {
            $this->originalValues = $previousOriginalValues;

            throw $exception;
        }
    }
}
