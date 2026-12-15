<?php

namespace CashierIyzico\Tests;

use CashierCore\CashierServiceProvider;
use CashierCore\Gateway\Data\CardData;
use CashierIyzico\Api\IyzicoClient;
use CashierIyzico\Api\Signature;
use CashierIyzico\Iyzico;
use CashierIyzico\IyzicoServiceProvider;
use CashierIyzico\Tests\Fixtures\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

abstract class TestCase extends OrchestraTestCase
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return [CashierServiceProvider::class, IyzicoServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('app.url', 'https://shop.test');
        $app['config']->set('app.key', 'base64:2fl+Ktvkfl+Fuz4Qp/A75G2RTiWVA/ZoKZvp6fiiM10=');
        $app['config']->set('cashier.gateway', 'iyzico');
        $app['config']->set('cashier-iyzico.sandbox', true);
        $app['config']->set('cashier-iyzico.api_key', 'sandbox-api-key');
        $app['config']->set('cashier-iyzico.secret_key', 'sandbox-secret-key');
        $app['config']->set('cashier-iyzico.base_url', 'https://sandbox-api.iyzipay.com');
        $app['config']->set('cashier-iyzico.merchant_id', '3404590');
        $app['config']->set('cashier-prices', [
            'basic-monthly' => ['product' => 'basic', 'name' => 'Basic', 'amount' => 10050, 'currency' => 'TRY', 'interval' => 'month'],
        ]);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/database/migrations');
        $this->loadMigrationsFrom(__DIR__.'/../vendor/kenarsuleyman/cashier-core/database/migrations');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function createCustomer(array $attributes = []): User
    {
        return User::create(array_merge([
            'name' => 'Ahmet Yılmaz',
            'email' => 'ahmet@example.com',
            'phone' => '+905350000000',
            'identity_number' => '74300864791',
            'address' => 'Altunizade Mah. No: 3',
            'city' => 'Istanbul',
            'country' => 'Turkey',
            'zip_code' => '34742',
        ], $attributes));
    }

    protected function card(string $number = '5528790000000008'): CardData
    {
        return new CardData($number, 'Ahmet Yilmaz', '12', (string) (now()->year + 3), '123');
    }

    protected function client(): IyzicoClient
    {
        return Iyzico::gateway()->client();
    }

    protected function signature(): Signature
    {
        return new Signature('sandbox-secret-key');
    }

    /**
     * Sign a fake iyzico response the way iyzico does, so signature verification passes.
     */
    protected function signed(array $response, array $fields): array
    {
        $response['signature'] = $this->signature()->forResponse($response, $fields);

        return $response;
    }
}
