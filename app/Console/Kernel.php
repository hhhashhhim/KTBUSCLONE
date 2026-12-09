<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */

    protected $commands = [
        \App\Console\Commands\OnlineReservedCancelTicket::class,
    ];

    protected function schedule(Schedule $schedule)
    {
        // $schedule->command('inspire')->hourly();
        $schedule->command('reserved:cancel')->everyFifteenMinutes();
        $schedule->command('jazzcash:check-pending-payment')->everyMinute();
        $schedule->command('qr:reconcile')->everyMinute()->withoutOverlapping();
        $schedule->command('daily:report')->dailyAt("11:00");
        $schedule->command('schedules:sync-upcoming')->dailyAt('00:05')->withoutOverlapping();
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
