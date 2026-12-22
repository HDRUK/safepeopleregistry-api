<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use App\Jobs\UpdateActionNotifications;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // $schedule->command('inspire')->hourly();
        $schedule->call(function () {
            UpdateActionNotifications::dispatch();
        })->everyMinute();

        // Commands set to run on Monday mornings, once a week.
        $schedule->command('app:checking-outstanding-user-invites')->weeklyOn(1,'9:30');
        $schedule->command('app:checking-outstanding-affiliation-information')->weeklyOn(1,'9:31');

    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');
        $this->load(__DIR__.'/Commands/Oneoff');

        require base_path('routes/console.php');
    }
}
