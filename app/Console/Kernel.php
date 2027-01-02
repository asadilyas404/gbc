<?php

namespace App\Console;

use App\Jobs\SyncBranchesRestaurantsJob;
use App\Jobs\SyncCustomersJob;
use App\Jobs\SyncEmployeesJob;
use App\Jobs\SyncFoodJob;
use App\Jobs\SyncCallCenterJob;
use App\Jobs\SyncOrdersJob;
use App\Jobs\SyncWhatsappLogJob;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [
        //
    ];

    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        // Always enqueue order sync on the database queue. This prevents a
        // cached QUEUE_CONNECTION=sync value from running the full sync inline
        // inside schedule:run. Five minutes is enough to protect the short
        // enqueue operation while keeping crash recovery bounded.
        $schedule->job(new SyncOrdersJob, null, 'database')->everyMinute()->withoutOverlapping(5);
        $schedule->job(new SyncCallCenterJob)->everyMinute()->withoutOverlapping();
        $schedule->job(new SyncBranchesRestaurantsJob)->everyTwoHours();
        $schedule->job(new SyncEmployeesJob)->everyFourHours();
        $schedule->job(new SyncFoodJob)->hourly();
        $schedule->job(new SyncCustomersJob)->everyFourHours();
        $schedule->job(new SyncWhatsappLogJob)->everyFiveMinutes()->withoutOverlapping();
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
