<?php

namespace CashierIyzico\Tests\Feature;

use CashierCore\Cashier;
use CashierCore\Events\GatewayCalled;
use CashierCore\Exceptions\GatewayMisconfigured;
use CashierCore\Models\Payment;
use CashierIyzico\Api\Signature;
use CashierIyzico\Iyzico;
use CashierIyzico\IyzicoConfig;
use CashierIyzico\IyzicoGateway;
use CashierIyzico\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

class DeveloperExperienceTest extends TestCase
{
    public function test_sandbox_mode_picks_the_sandbox_host(): void
    {
        $config = IyzicoConfig::fromConfig(['sandbox' => true, 'api_key' => 'sandbox-key', 'secret_key' => 'sandbox-secret']);

        $this->assertSame(IyzicoConfig::SANDBOX_URL, $config->baseUrl);
        $this->assertSame('iyzico', $config->gateway);
    }

    public function test_keys_are_required(): void
    {
        $this->expectException(GatewayMisconfigured::class);
        $this->expectExceptionMessage('set IYZICO_API_KEY and IYZICO_SECRET_KEY');

        IyzicoConfig::fromConfig(['sandbox' => true]);
    }

    public function test_sandbox_keys_are_refused_in_live_mode(): void
    {
        $this->expectException(GatewayMisconfigured::class);
        $this->expectExceptionMessage('while IYZICO_SANDBOX is false');

        IyzicoConfig::fromConfig(['sandbox' => false, 'api_key' => 'sandbox-key', 'secret_key' => 'secret']);
    }

    public function test_live_keys_are_refused_in_sandbox_mode(): void
    {
        $this->expectException(GatewayMisconfigured::class);
        $this->expectExceptionMessage('IYZICO_SANDBOX is true');

        IyzicoConfig::fromConfig(['sandbox' => true, 'api_key' => 'live-key', 'secret_key' => 'secret']);
    }

    public function test_connections_override_the_defaults_and_name_the_gateway(): void
    {
        config(['cashier-iyzico.connections.marketplace' => ['api_key' => 'sandbox-market', 'secret_key' => 'sandbox-market-secret', 'merchant_id' => '999']]);

        $market = Iyzico::gateway('marketplace');

        $this->assertInstanceOf(IyzicoGateway::class, $market);
        $this->assertSame('iyzico:marketplace', $market->name());
        $this->assertSame('sandbox-market', $market->config()->apiKey);
        $this->assertSame('999', $market->config()->merchantId);
        $this->assertSame(Cashier::gateway('iyzico:marketplace'), $market);
        $this->assertSame('iyzico', Iyzico::gateway()->name());
    }

    public function test_api_calls_are_reported_with_card_data_masked(): void
    {
        Event::fake([GatewayCalled::class]);
        Http::fake(['*/cardstorage/card' => Http::response(['status' => 'success', 'cardUserKey' => 'user-key-1', 'cardToken' => 'card-token-1', 'lastFourDigits' => '0008'])]);

        $this->createCustomer()->addPaymentMethod($this->card());

        Event::assertDispatched(GatewayCalled::class, function (GatewayCalled $event) {
            $this->assertSame('iyzico', $event->gateway);
            $this->assertSame('/cardstorage/card', $event->endpoint);
            $this->assertSame('***', $event->request['card']['cardNumber']);
            $this->assertSame('Ahmet Yilmaz', $event->request['card']['cardHolderName']);
            $this->assertSame('success', $event->response['status']);

            return true;
        });
    }

    public function test_on_session_flows_keep_their_data_in_the_payment_state(): void
    {
        Http::fake([
            '*/cardstorage/card' => Http::response(['status' => 'success', 'cardUserKey' => 'user-key-1', 'cardToken' => 'card-token-1', 'lastFourDigits' => '0008']),
            '*/payment/3dsecure/initialize' => fn (Request $request) => Http::response($this->signed([
                'status' => 'success', 'paymentId' => '555', 'conversationId' => $request['conversationId'], 'threeDSHtmlContent' => base64_encode('<form></form>'),
            ], Signature::THREEDS_INITIALIZE)),
            '*/checkoutform/initialize/auth/ecom' => fn (Request $request) => Http::response($this->signed([
                'status' => 'success', 'conversationId' => $request['conversationId'], 'token' => 'cf-token', 'checkoutFormContent' => '<script></script>',
            ], Signature::CHECKOUT_FORM_INITIALIZE)),
        ]);

        $user = $this->createCustomer();

        $threeDs = Payment::find($user->pay(5000, ['card' => $this->card(), 'save_card' => true])->payment()->id);
        $this->assertSame('3ds', $threeDs->gateway_state['flow']);
        $this->assertSame('card-token-1', $threeDs->gateway_state['savedCard']['token']);
        $this->assertSame($threeDs->idempotency_key, $threeDs->gateway_reference);

        $hosted = Payment::find($user->pay(5000)->payment()->id);
        $this->assertSame(['flow' => 'checkout_form', 'token' => 'cf-token'], $hosted->gateway_state);
        $this->assertSame('cf-token', $hosted->gateway_reference);
    }

    public function test_doctor_checks_the_api_keys(): void
    {
        Http::fake(['*/payment/iyzipos/installment' => Http::response(['status' => 'success', 'installmentDetails' => []])]);

        $this->artisan('cashier:doctor', ['--gateway' => ['iyzico']])
            ->expectsOutputToContain('configuration: sandbox')
            ->expectsOutputToContain('API: reachable, API keys accepted')
            ->assertSuccessful();
    }

    public function test_doctor_fails_on_rejected_keys(): void
    {
        Http::fake(['*/payment/iyzipos/installment' => Http::response(['status' => 'failure', 'errorCode' => '1001', 'errorMessage' => 'api bilgileri bulunamadı'])]);

        $this->artisan('cashier:doctor', ['--gateway' => ['iyzico']])
            ->expectsOutputToContain('API: 1001 api bilgileri bulunamadı')
            ->assertFailed();
    }
}
