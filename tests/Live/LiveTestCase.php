<?php

namespace CashierIyzico\Tests\Live;

use CashierIyzico\Tests\Fixtures\User;
use CashierIyzico\Tests\TestCase;
use Illuminate\Support\Str;

/**
 * Base class for tests that hit the real iyzico sandbox.
 *
 * Run with:
 *   IYZICO_SANDBOX_API_KEY=sandbox-... IYZICO_SANDBOX_SECRET_KEY=sandbox-... vendor/bin/phpunit --group live
 *
 * Tests are skipped when the credentials are missing, and refuse to run with non-sandbox keys.
 */
abstract class LiveTestCase extends TestCase
{
    /**
     * Sandbox test cards (ek-bilgiler/test-kartlari.md).
     */
    protected const CARD_SUCCESS = '5528790000000008';      // Halkbank, Master Card, credit

    protected const CARD_INSUFFICIENT_FUNDS = '4111111111111129';

    protected function setUp(): void
    {
        if (! static::apiKey() || ! static::secretKey()) {
            $this->markTestSkipped('Set IYZICO_SANDBOX_API_KEY and IYZICO_SANDBOX_SECRET_KEY to run the live iyzico sandbox tests.');
        }

        if (! str_starts_with(static::apiKey(), 'sandbox-')) {
            $this->fail('The live test suite only runs against the iyzico sandbox; IYZICO_SANDBOX_API_KEY must start with "sandbox-".');
        }

        parent::setUp();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.url', 'https://cashier-iyzico.test');
        $app['config']->set('cashier-iyzico.sandbox', true);
        $app['config']->set('cashier-iyzico.api_key', static::apiKey());
        $app['config']->set('cashier-iyzico.secret_key', static::secretKey());
        $app['config']->set('cashier-iyzico.merchant_id', static::env('IYZICO_SANDBOX_MERCHANT_ID'));
        $app['config']->set('cashier-iyzico.base_url', 'https://sandbox-api.iyzipay.com');
        $app['config']->set('cashier-iyzico.verify_response_signatures', true);
        $app['config']->set('cashier-prices', [
            'basic-monthly' => ['product' => 'basic', 'name' => 'Basic', 'amount' => 10050, 'currency' => 'TRY', 'interval' => 'month'],
            'pro-monthly' => ['product' => 'pro', 'name' => 'Pro', 'amount' => 30000, 'currency' => 'TRY', 'interval' => 'month'],
        ]);
    }

    protected static function apiKey(): ?string
    {
        return static::env('IYZICO_SANDBOX_API_KEY');
    }

    protected static function secretKey(): ?string
    {
        return static::env('IYZICO_SANDBOX_SECRET_KEY');
    }

    protected static function env(string $key): ?string
    {
        $value = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);

        return $value === false || $value === '' ? null : (string) $value;
    }

    /**
     * Create a customer with a unique email and GSM number.
     */
    protected function createLiveCustomer(array $attributes = []): User
    {
        $suffix = Str::lower(Str::random(10));

        return $this->createCustomer(array_merge([
            'email' => "cashier-iyzico+{$suffix}@example.com",
            'phone' => '+90535'.random_int(1000000, 9999999),
        ], $attributes));
    }
}
