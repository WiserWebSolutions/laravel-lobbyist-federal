<?php

namespace WiserWebSolutions\Lobbyist\Congress;

use Illuminate\Support\ServiceProvider;
use WiserWebSolutions\Lobbyist\Congress\Support\CongressClient;
use WiserWebSolutions\Lobbyist\LobbyistManager;

class CongressServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/lobbyist-congress.php', 'lobbyist-congress');
    }

    public function boot(): void
    {
        $this->publishes([__DIR__.'/../../config/lobbyist-congress.php' => config_path('lobbyist-congress.php')], 'lobbyist-congress-config');
        $this->app->resolving('lobbyist', function (LobbyistManager $manager): void {
            $manager->extend('congress.gov', fn () => new CongressDriver(new CongressClient(config('lobbyist-congress', []))));
            $manager->alias('congress', 'congress.gov');
            $manager->alias('us', 'congress.gov');
        });
    }
}
