<?php

namespace RodriguesKaua\RouteSweep;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\ServiceProvider;
use RodriguesKaua\RouteSweep\Console\SweepCommand;

class RouteSweepServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/route-sweep.php', 'route-sweep');

        $this->app->singleton(QueryCollector::class, fn (Application $app) => new QueryCollector(
            $app->basePath(),
            dirname(__DIR__).DIRECTORY_SEPARATOR.'src',
        ));
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__).'/lang', 'route-sweep');

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../config/route-sweep.php' => $this->app->configPath('route-sweep.php'),
        ], 'route-sweep-config');

        $this->publishes([
            dirname(__DIR__).'/lang' => $this->app->langPath('vendor/route-sweep'),
        ], 'route-sweep-lang');

        $this->app->make('events')->listen(
            QueryExecuted::class,
            fn (QueryExecuted $query) => $this->app->make(QueryCollector::class)->record($query)
        );

        $this->app->make('events')->listen(
            MessageLogged::class,
            fn (MessageLogged $log) => $this->app->make(QueryCollector::class)->recordLog($log)
        );

        $this->commands([SweepCommand::class]);
    }
}
