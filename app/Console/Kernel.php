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
    protected function schedule(Schedule $schedule)
    {
        // Keep measured skill demand in step with the job corpus. Cheap (one
        // pass over descriptions, no external API) so nightly is fine, and it
        // means displayed percentages never drift from the postings we hold.
        $schedule->command('skills:compute-prevalence')
            ->dailyAt('04:30')
            ->withoutOverlapping()
            ->runInBackground();

        // Classify provenance for anything added outside the scraper, so no
        // listing is ever shown without a verification verdict.
        $schedule->command('jobs:backfill-provenance')
            ->dailyAt('04:00')
            ->withoutOverlapping()
            ->runInBackground();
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
