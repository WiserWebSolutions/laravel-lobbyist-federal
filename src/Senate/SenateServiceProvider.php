<?php

namespace WiserWebSolutions\Lobbyist\Senate;

use Illuminate\Support\ServiceProvider;
use WiserWebSolutions\Lobbyist\LobbyistManager;
use WiserWebSolutions\Lobbyist\Senate\Support\SenateClient;

class SenateServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/lobbyist-senate.php', 'lobbyist-senate');
    }

    public function boot(): void
    {
        $this->publishes([__DIR__.'/../../config/lobbyist-senate.php' => config_path('lobbyist-senate.php')], 'lobbyist-senate-config');
        $this->app->resolving('lobbyist', function (LobbyistManager $manager): void {
            $manager->extend('senate.gov', fn () => new SenateDriver(new SenateClient(config('lobbyist-senate', []))));
        });
    }
}
