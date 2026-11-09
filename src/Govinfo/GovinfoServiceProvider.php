<?php

namespace WiserWebSolutions\Lobbyist\Govinfo;

use Illuminate\Support\ServiceProvider;
use WiserWebSolutions\Lobbyist\Govinfo\Support\GovinfoClient;
use WiserWebSolutions\Lobbyist\LobbyistManager;

class GovinfoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/lobbyist-govinfo.php', 'lobbyist-govinfo');
    }

    public function boot(): void
    {
        $this->publishes([__DIR__.'/../../config/lobbyist-govinfo.php' => config_path('lobbyist-govinfo.php')], 'lobbyist-govinfo-config');
        $this->app->resolving('lobbyist', function (LobbyistManager $manager): void {
            $manager->extend('govinfo.gov', fn () => new GovinfoDriver(new GovinfoClient(config('lobbyist-govinfo', []))));
            $manager->alias('govinfo', 'govinfo.gov');
        });
    }
}
