<?php

namespace CashierIyzico;

use CashierIyzico\Console\PlansCommand;
use CashierIyzico\Console\SyncCommand;
use CashierIyzico\Iyzico\IyzicoClient;
use CashierIyzico\Iyzico\Signature;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class CashierServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/cashier.php', 'cashier');

        $this->app->bind(IyzicoClient::class, function ($app) {
            $config = $app['config']['cashier'];

            return new IyzicoClient(
                $app->make(HttpFactory::class),
                (string) $config['api_key'],
                (string) $config['secret_key'],
                (string) $config['base_url'],
                [
                    'locale' => $config['locale'] ?? null,
                    'timeout' => $config['http']['timeout'] ?? 30,
                    'connect_timeout' => $config['http']['connect_timeout'] ?? 10,
                    'logger' => $config['logger'] ?? null,
                ],
            );
        });

        $this->app->bind(Signature::class, fn ($app) => new Signature((string) $app['config']['cashier.secret_key']));
    }

    public function boot(): void
    {
        $this->registerRoutes();
        $this->registerResources();
        $this->registerPublishing();
        $this->registerCommands();
    }

    protected function registerRoutes(): void
    {
        if (Cashier::$registersRoutes) {
            Route::group([
                'prefix' => config('cashier.path'),
                'as' => 'cashier.',
            ], function () {
                $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
            });
        }
    }

    protected function registerResources(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'cashier');
    }

    protected function registerPublishing(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/cashier.php' => $this->app->configPath('cashier.php'),
            ], 'cashier-config');

            $this->publishesMigrations([
                __DIR__.'/../database/migrations' => $this->app->databasePath('migrations'),
            ], 'cashier-migrations');

            $this->publishes([
                __DIR__.'/../resources/views' => $this->app->resourcePath('views/vendor/cashier'),
            ], 'cashier-views');
        }
    }

    protected function registerCommands(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                SyncCommand::class,
                PlansCommand::class,
            ]);
        }
    }
}
