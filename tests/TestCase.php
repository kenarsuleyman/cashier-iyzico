<?php

namespace CashierIyzico\Tests;

use CashierIyzico\Cashier;
use CashierIyzico\CashierServiceProvider;
use CashierIyzico\Tests\Fixtures\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

abstract class TestCase extends OrchestraTestCase
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return [CashierServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('cashier.api_key', 'sandbox-api-key');
        $app['config']->set('cashier.secret_key', 'sandbox-secret-key');
        $app['config']->set('cashier.base_url', 'https://sandbox-api.iyzipay.com');
        $app['config']->set('cashier.merchant_id', '3404590');

        Cashier::useCustomerModel(User::class);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/database/migrations');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }

    protected function createCustomer(array $attributes = []): User
    {
        return User::create(array_merge([
            'name' => 'Ahmet Yılmaz',
            'email' => 'ahmet@example.com',
            'phone' => '+905350000000',
            'identity_number' => '74300864791',
            'password' => 'secret',
        ], $attributes));
    }

    /**
     * Sign a fake iyzico response the way iyzico does, so signature verification passes.
     */
    protected function signed(array $response, array $fields): array
    {
        $response['signature'] = Cashier::signature()->forResponse($response, $fields);

        return $response;
    }
}
