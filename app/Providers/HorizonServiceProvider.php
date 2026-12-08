<?php

declare(strict_types=1);

namespace App\Providers;

use App\Enums\Telemetry\LogChannel;
use App\Guards\Admin\Roles\OperatorRole;
use App\Models\User;
use App\Notifications\PipelineAlert;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Events\LongWaitDetected;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        parent::boot();

        Event::listen(LongWaitDetected::class, static function (LongWaitDetected $event): void {
            try {
                $threshold = config("horizon.waits.{$event->connection}:{$event->queue}");
                $thresholdLabel = is_int($threshold) ? " (порог {$threshold}с)" : '';

                app(PipelineAlert::class)->notifyIncident(
                    key: "horizon_long_wait:{$event->connection}:{$event->queue}",
                    title: "Долгое ожидание очереди Horizon ({$event->queue})",
                    details: sprintf(
                        'Очередь %s (%s) ждёт %dс%s.',
                        $event->queue,
                        $event->connection,
                        $event->seconds,
                        $thresholdLabel,
                    ),
                    critical: true,
                );
            } catch (\Throwable $e) {
                LogChannel::Alerts->error('HorizonServiceProvider: failed to dispatch LongWaitDetected alert', [
                    'queue' => $event->queue,
                    'connection' => $event->connection,
                    'seconds' => $event->seconds,
                    'exception_class' => $e::class,
                ]);
            }
        });
    }

    /**
     * Configure the Horizon authorization services.
     */
    protected function authorization(): void
    {
        $this->gate();

        Horizon::auth(fn (Request $request): bool => Gate::check('viewHorizon', [$request->user()]));
    }

    /**
     * Register the Horizon gate.
     *
     * This gate determines who can access Horizon in non-local environments.
     */
    protected function gate(): void
    {
        Gate::define('viewHorizon', fn (?User $user = null): bool => $user !== null && ($user->isSuperAdmin() || $user->hasRole(OperatorRole::class)));
    }
}
