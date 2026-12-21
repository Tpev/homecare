<?php

namespace App\Providers;

use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\ServiceProvider;

class PlayForMemoriesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadRoutesFrom(base_path('routes/play-for-memories.php'));

        if ($this->app->runningInConsole()) {
            Schedule::command('memories:prune')->dailyAt('03:35')->withoutOverlapping();
        }
    }
}
