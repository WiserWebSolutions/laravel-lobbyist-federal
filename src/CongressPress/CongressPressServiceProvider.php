<?php

namespace WiserWebSolutions\Lobbyist\CongressPress;

use Illuminate\Support\ServiceProvider;
use WiserWebSolutions\Lobbyist\LobbyistManager;

class CongressPressServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/lobbyist-congress-press.php', 'lobbyist-congress-press');
    }

    public function boot(): void
    {
        $this->app->resolving('lobbyist', function (LobbyistManager $manager): void {
            $manager->extend('congress-press', fn () => new CongressPressDriver);
        });
    }
}
