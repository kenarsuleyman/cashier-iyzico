<?php

namespace CashierIyzico;

use CashierCore\Cashier;
use CashierIyzico\Iyzico\IyzicoClient;
use CashierIyzico\Iyzico\Signature;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;

class IyzicoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/cashier-iyzico.php', 'cashier-iyzico');

        $this->app->bind(IyzicoClient::class, function ($app) {
            $config = $app['config']['cashier-iyzico'];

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

        $this->app->bind(Signature::class, fn ($app) => new Signature((string) $app['config']['cashier-iyzico.secret_key']));

        $this->app->bind(IyzicoGateway::class, fn ($app) => new IyzicoGateway($app->make(IyzicoClient::class), $app->make(Signature::class)));
    }

    public function boot(): void
    {
        Cashier::extend('iyzico', fn ($app) => $app->make(IyzicoGateway::class));

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/cashier-iyzico.php' => $this->app->configPath('cashier-iyzico.php'),
            ], 'cashier-iyzico-config');
        }
    }
}
