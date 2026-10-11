<?php

namespace CashierIyzico;

use CashierCore\Cashier;
use Illuminate\Support\ServiceProvider;

class IyzicoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/cashier-iyzico.php', 'cashier-iyzico');

        // The default connection; others resolve through Cashier::gateway('iyzico:name') / Iyzico::gateway('name').
        $this->app->bind(IyzicoGateway::class, fn ($app) => IyzicoGateway::make(IyzicoConfig::fromConfig($app['config']['cashier-iyzico'])));
    }

    public function boot(): void
    {
        Cashier::extend('iyzico', fn ($app, ?string $connection = null) => $connection === null
            ? $app->make(IyzicoGateway::class)
            : IyzicoGateway::make(IyzicoConfig::fromConfig($app['config']['cashier-iyzico'], $connection)));

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/cashier-iyzico.php' => $this->app->configPath('cashier-iyzico.php'),
            ], 'cashier-iyzico-config');
        }
    }
}
