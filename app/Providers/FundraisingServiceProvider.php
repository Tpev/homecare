<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class FundraisingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadRoutesFrom(base_path('routes/fundraising.php'));
    }
}
