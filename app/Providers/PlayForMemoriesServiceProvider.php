<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class PlayForMemoriesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadRoutesFrom(base_path('routes/play-for-memories.php'));
    }
}
