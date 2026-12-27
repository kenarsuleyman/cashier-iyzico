<?php

namespace CashierIyzico\Tests\Feature;

use CashierCore\Billing\BillingRunner;
use CashierCore\Enums\DeclineType;
use CashierCore\Enums\PaymentStatus;
use CashierCore\Enums\SubscriptionStatus;
use CashierCore\Exceptions\IncompletePayment;
use CashierCore\Exceptions\InvalidGatewayRequest;
use CashierCore\Models\Payment;
use CashierIyzico\Api\Requests\PaymentPayload;
use CashierIyzico\Api\Signature;
use CashierIyzico\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

class IyzicoGatewayTest extends TestCase
{
    protected function storedCardResponse(): array
    {
        return [
            'status' => 'success',
            'cardUserKey' => 'user-key-1',
            'cardToken' => 'card-token-1',
            'binNumber' => '55287900',
            'lastFourDigits' => '0008',
            'cardType' => 'CREDIT_CARD',
            'cardAssociation' => 'MASTER_CARD',
            'cardBankName' => 'Halkbank',
        ];
    }

    protected function paymentResponse(Request $request, array $overrides = []): array
    {
        return $this->signed(array_merge([
            'status' => 'success',
            'conversationId' => $request['conversationId'],
            'paymentId' => '38232883',
            'price' => (float) ($request['price'] ?? $request['paidPrice']),
            'paidPrice' => (float) $request['paidPrice'],
            'currency' => $request['currency'],
            'basketId' => $request['basketId'],
            'fraudStatus' => 1,
            'lastFourDigits' => '0008',
        ], $overrides), Signature::PAYMENT);
    }

    public function test_save_card_and_charge_a_subscription_with_paymentgroup_subscription(): void
    {
        Http::fake([
            '*/cardstorage/card' => Http::response($this->storedCardResponse()),
            '*/payment/auth' => fn (Request $request) => Http::response($this->paymentResponse($request)),
        ]);

        $user = $this->createCustomer();
        $method = $user->addPaymentMethod($this->card());

        $this->assertSame('MASTER_CARD', $method->brand);
        $this->assertSame('credit', $method->type);
        $this->assertSame('user-key-1', $user->cashierCustomer()->reference);

        $subscription = $user->newSubscription('default', 'basic-monthly')->create();

        $this->assertSame(SubscriptionStatus::Active, $subscription->status);

        Http::assertSent(function (Request $request) {
            if (! str_ends_with($request->url(), '/payment/auth')) {
                return false;
            }

            $this->assertSame(['cardUserKey' => 'user-key-1', 'cardToken' => 'card-token-1'], $request['paymentCard']);
            $this->assertSame('SUBSCRIPTION', $request['paymentGroup']);
            $this->assertSame('100.5', $request['price']);
            $this->assertSame('100.5', $request['basketItems'][0]['price']);
            $this->assertSame(Payment::first()->idempotency_key, $request['conversationId']);
            $this->assertSame(PaymentPayload::basketId($request['conversationId']), $request['basketId']);
            $this->assertSame('74300864791', $request['buyer']['identityNumber']);

            return true;
        });
    }

    public static function declines(): array
    {
        return [
            'insufficient funds' => ['10051', DeclineType::Soft],
            'expired card' => ['10054', DeclineType::Hard],
            'stolen card' => ['10043', DeclineType::Hard],
            'debit card needs 3DS' => ['10217', DeclineType::Authentication],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('declines')]
    public function test_declines_are_mapped_to_soft_hard_and_authentication(string $code, DeclineType $type): void
    {
        Http::fake([
            '*/cardstorage/card' => Http::response($this->storedCardResponse()),
            '*/payment/auth' => Http::response(['status' => 'failure', 'errorCode' => $code, 'errorMessage' => 'Declined '.$code]),
        ]);

        $user = $this->createCustomer();
        $user->addPaymentMethod($this->card());

        try {
            $user->charge(5000);
            $this->fail('Expected an exception.');
        } catch (IncompletePayment $e) {
            $this->assertSame($code, $e->payment->failure_code);
            $this->assertSame($type, $e->payment->decline_type);
        }
    }

    public function test_server_errors_and_bad_signatures_are_unknown_and_reconciled_by_conversation_id(): void
    {
        $detail = null;

        Http::fake([
            '*/cardstorage/card' => Http::response($this->storedCardResponse()),
            '*/payment/auth' => Http::response('<html>502</html>', 502),
            '*/payment/detail' => function (Request $request) use (&$detail) {
                $detail = $request;

                return Http::response($this->signed([
                    'status' => 'success', 'paymentStatus' => 'SUCCESS', 'paymentId' => '777', 'price' => 50.0, 'paidPrice' => 50.0,
                    'currency' => 'TRY', 'basketId' => 'B', 'conversationId' => $request['conversationId'],
                ], Signature::PAYMENT));
            },
        ]);

        $user = $this->createCustomer();
        $user->addPaymentMethod($this->card());

        try {
            $user->charge(5000);
        } catch (IncompletePayment $e) {
            $payment = $e->payment;
        }

        $this->assertSame(PaymentStatus::Processing, $payment->status);

        Carbon::setTestNow(now()->addMinutes(3));
        app(BillingRunner::class)->run();

        $this->assertSame($payment->idempotency_key, $detail['paymentConversationId']);
        $this->assertTrue($payment->fresh()->isSucceeded());
        $this->assertSame('777', $payment->fresh()->gateway_payment_id);
    }

    public function test_unknown_conversation_id_is_not_found(): void
    {
        Http::fake(['*/payment/detail' => Http::response(['status' => 'failure', 'errorCode' => '5087', 'errorMessage' => 'Ödeme kaydı bulunamadı'])]);

        $this->assertNull(app(\CashierIyzico\IyzicoGateway::class)->findPayment(\CashierCore\Gateway\Data\PaymentLookup::byIdempotencyKey('ck_x')));
    }

    public function test_rejected_requests_throw_instead_of_declining(): void
    {
        Http::fake([
            '*/cardstorage/card' => Http::response($this->storedCardResponse()),
            '*/payment/auth' => Http::response(['status' => 'failure', 'errorCode' => '1001', 'errorMessage' => 'api bilgileri bulunamadı']),
        ]);

        $user = $this->createCustomer();
        $user->addPaymentMethod($this->card());

        try {
            $user->charge(5000);
        } catch (IncompletePayment $e) {
            $this->assertSame('1001', $e->payment->failure_code);
            $this->assertSame(DeclineType::Hard, $e->payment->decline_type);
        }
    }

    public function test_card_storage_errors_throw(): void
    {
        Http::fake(['*/cardstorage/card' => Http::response(['status' => 'failure', 'errorCode' => '3007', 'errorMessage' => 'Kart numarası geçersiz'])]);

        $this->expectException(InvalidGatewayRequest::class);
        $this->createCustomer()->addPaymentMethod($this->card('1234'));
    }

    public function test_subscription_checkout_with_3ds_saves_the_card_and_renews_off_session(): void
    {
        $callbackUrl = null;

        Http::fake([
            // The card is stored first: registerCard=1 on 3DS does not return a token.
            '*/cardstorage/card' => Http::response(['cardToken' => 'card-token-3ds'] + $this->storedCardResponse()),
            '*/payment/3dsecure/initialize' => function (Request $request) use (&$callbackUrl) {
                $callbackUrl = $request['callbackUrl'];
                $this->assertSame(['cardUserKey' => 'user-key-1', 'cardToken' => 'card-token-3ds'], $request['paymentCard']);

                return Http::response($this->signed([
                    'status' => 'success', 'paymentId' => '555', 'conversationId' => $request['conversationId'],
                    'threeDSHtmlContent' => base64_encode('<form id="bank"></form>'),
                ], Signature::THREEDS_INITIALIZE));
            },
            '*/payment/v2/3dsecure/auth' => fn (Request $request) => Http::response($this->paymentResponse($request, [
                'price' => (float) $request['paidPrice'], 'cardAssociation' => 'MASTER_CARD', 'cardType' => 'CREDIT_CARD',
            ])),
            '*/payment/auth' => fn (Request $request) => Http::response($this->paymentResponse($request)),
        ]);

        $user = $this->createCustomer();

        $checkout = $user->newSubscription('default', 'basic-monthly')->checkout([
            'card' => $this->card(),
            'success_url' => 'https://shop.test/welcome',
        ]);

        $this->assertStringContainsString('<form id="bank">', $checkout->toResponse(request())->getContent());
        $payment = $checkout->payment();
        $this->assertSame(route('cashier.callback', ['iyzico', $payment->id]), $callbackUrl);

        // The bank posts back to the callback.
        $callback = ['status' => 'success', 'paymentId' => '555', 'conversationData' => '', 'conversationId' => $payment->idempotency_key, 'mdStatus' => '1'];
        $callback['signature'] = $this->signature()->forResponse($callback, Signature::THREEDS_CALLBACK);

        $this->post(route('cashier.callback', ['iyzico', $payment->id]), $callback)->assertRedirect();

        $subscription = $user->subscription();
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);
        $this->assertSame('card-token-3ds', $subscription->paymentMethod->token);
        $this->assertSame('0008', $subscription->paymentMethod->last_four);
        $this->assertSame(12, $subscription->paymentMethod->exp_month);
        $this->assertSame('user-key-1', $user->cashierCustomer()->reference);

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/payment/v2/3dsecure/auth')
            && $request['paymentId'] === '555'
            && $request['paidPrice'] === '100.5'
            && $request['basketId'] === PaymentPayload::basketId($payment->idempotency_key));

        // Renewal: off-session with the token saved during 3DS.
        Carbon::setTestNow(now()->addMonth()->addMinute());
        app(BillingRunner::class)->run();

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/payment/auth')
            && $request['paymentCard'] === ['cardUserKey' => 'user-key-1', 'cardToken' => 'card-token-3ds']);
        $this->assertTrue($subscription->invoices()->first()->isPaid());
    }

    public function test_a_card_stored_for_a_failed_3ds_payment_is_deleted(): void
    {
        Http::fake([
            '*/cardstorage/card' => Http::response($this->storedCardResponse()),
            '*/payment/3dsecure/initialize' => fn (Request $request) => Http::response($this->signed([
                'status' => 'success', 'paymentId' => '555', 'conversationId' => $request['conversationId'], 'threeDSHtmlContent' => base64_encode('<form></form>'),
            ], Signature::THREEDS_INITIALIZE)),
        ]);

        $user = $this->createCustomer();
        $payment = $user->pay(5000, ['card' => $this->card(), 'save_card' => true])->payment();

        $callback = ['status' => 'failure', 'paymentId' => '555', 'conversationData' => '', 'conversationId' => $payment->idempotency_key, 'mdStatus' => '0'];
        $callback['signature'] = $this->signature()->forResponse($callback, Signature::THREEDS_CALLBACK);
        $this->post(route('cashier.callback', ['iyzico', $payment->id]), $callback);

        $this->assertSame(PaymentStatus::Failed, $payment->fresh()->status);
        $this->assertFalse($user->hasPaymentMethod());
        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/cardstorage/card')
            && $request['cardUserKey'] === 'user-key-1' && $request['cardToken'] === 'card-token-1');
    }

    public function test_checkout_form_paid_with_an_already_stored_card_links_that_card(): void
    {
        Http::fake([
            '*/cardstorage/cards' => Http::response(['status' => 'success', 'cardUserKey' => 'user-key-1', 'cardDetails' => [
                ['cardToken' => 'other-card', 'binNumber' => '45435900', 'lastFourDigits' => '0006', 'cardAssociation' => 'VISA'],
                ['cardToken' => 'card-token-1', 'binNumber' => '55287900', 'lastFourDigits' => '0008', 'cardAssociation' => 'MASTER_CARD'],
            ]]),
            '*/checkoutform/initialize/auth/ecom' => function (Request $request) {
                $this->assertSame('user-key-1', $request['cardUserKey']);

                return Http::response($this->signed([
                    'status' => 'success', 'conversationId' => $request['conversationId'], 'token' => 'cf-token', 'checkoutFormContent' => '<script></script>', 'tokenExpireTime' => 1800,
                ], Signature::CHECKOUT_FORM_INITIALIZE));
            },
            // The customer picked a stored card, so no cardUserKey/cardToken come back.
            '*/checkoutform/auth/ecom/detail' => fn (Request $request) => Http::response($this->signed([
                'status' => 'success', 'paymentStatus' => 'SUCCESS', 'paymentId' => '888', 'conversationId' => $request['conversationId'],
                'price' => 50.0, 'paidPrice' => 50.0, 'currency' => 'TRY', 'basketId' => 'B1', 'token' => 'cf-token',
                'binNumber' => '552879', 'lastFourDigits' => '0008',
            ], Signature::CHECKOUT_FORM_RESULT)),
        ]);

        $user = $this->createCustomer();
        $user->cashierCustomer('iyzico')->forceFill(['reference' => 'user-key-1'])->save();

        $payment = $user->pay(5000, ['save_card' => true])->payment();
        $this->post(route('cashier.callback', ['iyzico', $payment->id]), ['token' => 'cf-token']);

        $this->assertTrue($payment->fresh()->isSucceeded());
        $this->assertSame('card-token-1', $payment->fresh()->paymentMethod->token);
    }

    public function test_tampered_3ds_callbacks_are_rejected(): void
    {
        Http::fake(['*/payment/3dsecure/initialize' => fn (Request $request) => Http::response([
            'status' => 'success', 'paymentId' => '555', 'conversationId' => $request['conversationId'], 'threeDSHtmlContent' => base64_encode('<form></form>'),
        ])]);

        $user = $this->createCustomer();
        $payment = $user->pay(5000, ['card' => $this->card()])->payment();

        $callback = ['status' => 'success', 'paymentId' => '555', 'conversationData' => '', 'conversationId' => $payment->idempotency_key, 'mdStatus' => '1', 'signature' => str_repeat('a', 64)];
        $this->post(route('cashier.callback', ['iyzico', $payment->id]), $callback);

        $this->assertSame('invalid_signature', $payment->fresh()->failure_code);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '3dsecure/auth'));
    }

    public function test_checkout_form_redirects_to_iyzico_and_completes_by_token(): void
    {
        Http::fake([
            '*/checkoutform/initialize/auth/ecom' => fn (Request $request) => Http::response($this->signed([
                'status' => 'success', 'conversationId' => $request['conversationId'], 'token' => 'cf-token',
                'checkoutFormContent' => '<script></script>', 'paymentPageUrl' => 'https://sandbox-cpp.iyzipay.com?token=cf-token', 'tokenExpireTime' => 1800,
            ], Signature::CHECKOUT_FORM_INITIALIZE)),
            '*/checkoutform/auth/ecom/detail' => fn (Request $request) => Http::response($this->signed([
                'status' => 'success', 'paymentStatus' => 'SUCCESS', 'paymentId' => '888', 'conversationId' => $request['conversationId'],
                'price' => 50.0, 'paidPrice' => 50.0, 'currency' => 'TRY', 'basketId' => 'B1', 'token' => 'cf-token',
                'cardUserKey' => 'user-key-cf', 'cardToken' => 'card-token-cf', 'lastFourDigits' => '0008',
            ], Signature::CHECKOUT_FORM_RESULT)),
        ]);

        $user = $this->createCustomer();
        $checkout = $user->pay(5000, ['save_card' => true, 'success_url' => 'https://shop.test/ok']);

        $this->assertSame('https://sandbox-cpp.iyzipay.com?token=cf-token', $checkout->url());

        $this->post(route('cashier.callback', ['iyzico', $checkout->payment()->id]), ['token' => 'cf-token'])
            ->assertRedirect('https://shop.test/ok?payment='.$checkout->payment()->id.'&success=1');

        $this->assertTrue($checkout->payment()->fresh()->isSucceeded());
        $this->assertSame('card-token-cf', $user->defaultPaymentMethod()->token);
        $this->assertSame('user-key-cf', $user->cashierCustomer()->reference);

        // A callback with another token is rejected.
        $other = $user->pay(5000)->payment();
        $this->post(route('cashier.callback', ['iyzico', $other->id]), ['token' => 'someone-elses-token']);
        $this->assertSame('invalid_signature', $other->fresh()->failure_code);
    }

    public function test_payments_are_refundable_for_a_year(): void
    {
        $payment = new \CashierCore\Models\Payment(['gateway' => 'iyzico', 'status' => 'succeeded', 'amount' => 10000, 'refunded_amount' => 0, 'currency' => 'TRY']);

        $payment->paid_at = now()->subDays(364);
        $this->assertTrue($payment->isRefundable());

        $payment->paid_at = now()->subDays(366);
        $this->assertFalse($payment->isRefundable());
    }

    public function test_refunds_use_v2_amount_based_refunds(): void
    {
        Http::fake([
            '*/cardstorage/card' => Http::response($this->storedCardResponse()),
            '*/payment/auth' => fn (Request $request) => Http::response($this->paymentResponse($request)),
            '*/v2/payment/refund' => fn (Request $request) => Http::response($this->signed([
                'status' => 'success', 'paymentId' => '38232883', 'price' => 25.0, 'currency' => 'TRY', 'conversationId' => $request['conversationId'],
            ], Signature::REFUND)),
        ]);

        $user = $this->createCustomer();
        $user->addPaymentMethod($this->card());
        $refund = $user->charge(10000)->refund(2500);

        $this->assertTrue($refund->isSucceeded());
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/v2/payment/refund')
            && $request['paymentId'] === '38232883' && $request['price'] === '25');
    }

    public function test_v3_signed_webhooks_finalize_payments(): void
    {
        $user = $this->createCustomer();
        $payment = Payment::create([
            'billable_type' => $user->getMorphClass(), 'billable_id' => $user->id, 'gateway' => 'iyzico',
            'idempotency_key' => 'ck_webhook', 'amount' => 5000, 'currency' => 'TRY', 'status' => PaymentStatus::Processing,
        ]);

        $payload = ['paymentConversationId' => 'ck_webhook', 'merchantId' => 3404590, 'paymentId' => 999, 'status' => 'SUCCESS', 'iyziEventType' => 'API_AUTH', 'iyziPaymentId' => 999];
        $signature = hash_hmac('sha256', 'sandbox-secret-key'.'API_AUTH'.'999'.'ck_webhook'.'SUCCESS', 'sandbox-secret-key');

        $this->postJson(route('cashier.webhook', 'iyzico'), $payload)->assertForbidden();
        $this->postJson(route('cashier.webhook', 'iyzico'), $payload, ['X-IYZ-SIGNATURE-V3' => $signature])->assertOk();

        $this->assertTrue($payment->fresh()->isSucceeded());
        $this->assertSame('999', $payment->fresh()->gateway_payment_id);
    }
}
