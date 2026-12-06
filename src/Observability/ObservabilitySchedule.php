<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Observability;

use Illuminate\Console\Scheduling\Schedule;
use Laravel\Horizon\Horizon;
use Laravel\Telescope\Telescope;
use Spatie\Health\Commands\RunHealthChecksCommand;

final class ObservabilitySchedule
{
    public static function register(Schedule $schedule, ?int $telescopePruneHours = null): void
    {
        $pruneHours = $telescopePruneHours ?? (int) config('filament-kit.observability.telescope_prune_hours', 48);

        if (class_exists(Telescope::class)) {
            $schedule->command("telescope:prune --hours={$pruneHours}")->daily()->onOneServer()->withoutOverlapping();
        }

        if (class_exists(Horizon::class)) {
            $schedule->command('horizon:snapshot')->everyFiveMinutes()->onOneServer()->withoutOverlapping();
        }

        if (class_exists(RunHealthChecksCommand::class)) {
            $schedule->command(RunHealthChecksCommand::class)->everyFiveMinutes()->onOneServer()->withoutOverlapping();
        }
    }
}
