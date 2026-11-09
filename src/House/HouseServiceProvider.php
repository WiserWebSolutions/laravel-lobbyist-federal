<?php

namespace WiserWebSolutions\Lobbyist\House;

use Illuminate\Support\ServiceProvider;
use WiserWebSolutions\Lobbyist\House\Support\HouseClient;
use WiserWebSolutions\Lobbyist\LobbyistManager;

class HouseServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/lobbyist-house.php', 'lobbyist-house');
    }

    public function boot(): void
    {
        $this->publishes([__DIR__.'/../../config/lobbyist-house.php' => config_path('lobbyist-house.php')], 'lobbyist-house-config');
        $this->app->resolving('lobbyist', function (LobbyistManager $manager): void {
            $manager->extend('clerk.house.gov', fn () => new HouseDriver(new HouseClient(config('lobbyist-house', []))));
        });
    }
}
