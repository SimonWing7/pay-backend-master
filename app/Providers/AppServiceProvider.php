<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // $time->dubai(): the same moment in Dubai time, for showing to people.
        // Stored times stay in UTC. Safe to call twice.
        \Illuminate\Support\Carbon::macro('dubai', function () {
            /** @var \Illuminate\Support\Carbon $this */
            return $this->copy()->setTimezone(config('app.display_timezone', 'Asia/Dubai'));
        });
    }
}
