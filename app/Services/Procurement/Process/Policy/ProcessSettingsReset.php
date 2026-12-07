<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Policy;

use Illuminate\Container\Container;
use Spatie\LaravelSettings\SettingsContainer;

/**
 * Drops resolved Spatie Settings instances from the Laravel container between
 * Horizon jobs and Process Core daemon ticks so Redis/DB updates take effect immediately.
 */
final class ProcessSettingsReset
{
    public static function forgetAll(?Container $container = null): void
    {
        $app = $container ?? Container::getInstance();
        if (! class_exists(SettingsContainer::class)) {
            return;
        }

        foreach ($app->make(SettingsContainer::class)->getSettingClasses() as $settingsClass) {
            if (is_string($settingsClass)) {
                $app->forgetInstance($settingsClass);
            }
        }
    }
}
