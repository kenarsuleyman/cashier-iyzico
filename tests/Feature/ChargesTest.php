<?php

namespace CashierIyzico\Tests\Feature;

use CashierIyzico\Events\PaymentFailed;
use CashierIyzico\Events\PaymentSucceeded;
use CashierIyzico\Exceptions\IncompletePayment;
use CashierIyzico\Exceptions\InvalidCustomer;
use CashierIyzico\Exceptions\InvalidSignature;
use CashierIyzico\Iyzico\Signature;
use CashierIyzico\Payments;
use CashierIyzico\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

class ChargesTest extends TestCase
{
    protected function paymentResponse(array $overrides = []): array
    {
        return $this->signed(array_merge([
            'status' => 'success',
            'locale' => 'tr',
            'conversationId' => 'conv-1',
            'price' => 100.5,
            'paidPrice' => 100.5,
            'installment' => 1,
            'paymentId' => '22416032',
            'fraudStatus' => 1,
            'cardType' => 'CREDIT_CARD',
            'cardAssociation' => 'MASTER_CARD',
            'lastFourDigits' => '0008',
            'basketId' => 'B1',
            'currency' => 'TRY',
            'itemTransactions' => [['itemId' => 'ITEM-1', 'paymentTransactionId' => '4977', 'price' => 100.5]],
        ], $overrides), Signature::PAYMENT);
    }

    public function test_charging_a_stored_card(): void
    {
        Http::fake(['*/payment/auth' => Http::response($this->paymentResponse())]);

        $user = $this->createCustomer(['iyzico_card_user_key' => 'user-key', 'iyzico_card_token' => 'card-token']);

        $payment = $user->charge(10050, null, ['description' => 'Pro upgrade', 'conversationId' => 'conv-1', 'basketId' => 'B1']);

        $this->assertTrue($payment->isSucceeded());
        $this->assertSame('22416032', $payment->id());
        $this->assertSame(10050, $payment->rawAmount());
        $this->assertSame('0008', $payment->lastFour());

        Http::assertSent(function (Request $request) {
            $this->assertSame('100.5', $request['price']);
            $this->assertSame('100.5', $request['paidPrice']);
            $this->assertSame('TRY', $request['currency']);
            $this->assertSame(['cardUserKey' => 'user-key', 'cardToken' => 'card-token'], $request['paymentCard']);
            $this->assertSame('74300864791', $request['buyer']['identityNumber']);
            $this->assertSame('Istanbul', $request['buyer']['city']);
            $this->assertSame('Pro upgrade', $request['basketItems'][0]['name']);
            $this->assertSame('100.5', $request['basketItems'][0]['price']);
            $this->assertSame('VIRTUAL', $request['basketItems'][0]['itemType']);

            return true;
        });
    }

    public function test_basket_items_must_add_up_to_the_amount(): void
    {
        Http::fake();

        $user = $this->createCustomer(['iyzico_card_user_key' => 'user-key', 'iyzico_card_token' => 'card-token']);

        $this->expectException(\InvalidArgumentException::class);

        $user->charge(1000, null, ['basketItems' => [
            ['id' => 'A', 'name' => 'A', 'price' => 600],
            ['id' => 'B', 'name' => 'B', 'price' => 300],
        ]]);
    }

    public function test_charging_without_a_card_requires_a_stored_card(): void
    {
        $this->expectException(InvalidCustomer::class);

        $this->createCustomer()->charge(1000);
    }

    public function test_declined_charges_throw_incomplete_payment(): void
    {
        Http::fake(['*/payment/auth' => Http::response([
            'status' => 'failure',
            'errorCode' => '10051',
            'errorMessage' => 'Kart limiti yetersiz, yetersiz bakiye',
            'errorGroup' => 'NOT_SUFFICIENT_FUNDS',
        ])]);

        try {
            $this->createCustomer()->charge(1000, [
                'cardHolderName' => 'Ahmet Yilmaz',
                'cardNumber' => '4111111111111129',
                'expireMonth' => '12',
                'expireYear' => '2030',
                'cvc' => '123',
            ]);

            $this->fail('Expected exception.');
        } catch (IncompletePayment $e) {
            $this->assertSame('10051', $e->errorCode);
            $this->assertSame('NOT_SUFFICIENT_FUNDS', $e->errorGroup);
        }
    }

    public function test_fraud_rejected_payments_are_not_successful(): void
    {
        Http::fake(['*/payment/auth' => Http::response($this->paymentResponse(['fraudStatus' => -1]))]);

        $user = $this->createCustomer(['iyzico_card_user_key' => 'user-key', 'iyzico_card_token' => 'card-token']);

        $this->expectException(IncompletePayment::class);

        $user->charge(10050, null, ['conversationId' => 'conv-1', 'basketId' => 'B1']);
    }

    public function test_tampered_response_signatures_are_rejected(): void
    {
        $response = $this->paymentResponse();
        $response['paidPrice'] = 1.0;

        Http::fake(['*/payment/auth' => Http::response($response)]);

        $user = $this->createCustomer(['iyzico_card_user_key' => 'user-key', 'iyzico_card_token' => 'card-token']);

        $this->expectException(InvalidSignature::class);

        $user->charge(10050, null, ['conversationId' => 'conv-1', 'basketId' => 'B1']);
    }

    public function test_threeds_payments_are_completed_in_the_callback(): void
    {
        Event::fake([PaymentSucceeded::class]);

        Http::fake([
            '*/payment/3dsecure/initialize' => Http::response($this->signed([
                'status' => 'success',
                'conversationId' => 'conv-3ds',
                'paymentId' => '555',
                'threeDSHtmlContent' => base64_encode('<form id="bank">redirect</form>'),
            ], Signature::THREEDS_INITIALIZE)),
            '*/payment/v2/3dsecure/auth' => Http::response($this->paymentResponse([
                'conversationId' => 'conv-3ds', 'paymentId' => '555', 'basketId' => 'B3',
            ])),
        ]);

        $user = $this->createCustomer();

        $challenge = $user->chargeWithThreeds(10050, [
            'cardHolderName' => 'Ahmet Yilmaz',
            'cardNumber' => '5528790000000008',
            'expireMonth' => '12',
            'expireYear' => '2030',
            'cvc' => '123',
        ], [
            'conversationId' => 'conv-3ds',
            'basketId' => 'B3',
            'success_url' => 'https://app.test/thanks',
            'failure_url' => 'https://app.test/checkout',
        ]);

        $this->assertSame('<form id="bank">redirect</form>', $challenge->toResponse(request())->getContent());

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/payment/3dsecure/initialize')
            && str_ends_with($request['callbackUrl'], '/iyzico/callback/3ds'));

        $callback = [
            'status' => 'success',
            'paymentId' => '555',
            'conversationData' => '',
            'conversationId' => 'conv-3ds',
            'mdStatus' => '1',
        ];
        $callback['signature'] = hash_hmac('sha256', ':conv-3ds:1:555:success', 'sandbox-secret-key');

        $this->post(route('cashier.callback.3ds'), $callback)
            ->assertRedirect('https://app.test/thanks?payment_id=555&success=1');

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/payment/v2/3dsecure/auth')
            && $request['paymentId'] === '555'
            && $request['paidPrice'] === '100.5'
            && $request['basketId'] === 'B3'
            && $request['currency'] === 'TRY');

        Event::assertDispatched(PaymentSucceeded::class, fn ($event) => $event->payment->id() === '555');
    }

    public function test_failed_threeds_verification_redirects_to_the_failure_url(): void
    {
        Event::fake([PaymentFailed::class]);

        Http::fake([
            '*/payment/3dsecure/initialize' => Http::response([
                'status' => 'success',
                'conversationId' => 'conv-3ds',
                'paymentId' => '555',
                'threeDSHtmlContent' => base64_encode('<form></form>'),
            ]),
        ]);

        $user = $this->createCustomer();

        $user->chargeWithThreeds(1000, ['cardNumber' => '5528790000000008'], [
            'conversationId' => 'conv-3ds',
            'success_url' => 'https://app.test/thanks',
            'failure_url' => 'https://app.test/checkout',
        ]);

        $response = $this->post(route('cashier.callback.3ds'), [
            'status' => 'failure',
            'paymentId' => '555',
            'conversationId' => 'conv-3ds',
            'mdStatus' => '0',
        ]);

        $response->assertRedirect();
        $this->assertStringStartsWith('https://app.test/checkout?success=0', $response->headers->get('Location'));

        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '3dsecure/auth'));
        Event::assertDispatched(PaymentFailed::class);
    }

    public function test_checkout_form_payments(): void
    {
        Event::fake([PaymentSucceeded::class]);

        Http::fake([
            '*/payment/iyzipos/checkoutform/initialize/auth/ecom' => Http::response($this->signed([
                'status' => 'success',
                'conversationId' => 'conv-cf',
                'token' => 'cf-token',
                'checkoutFormContent' => '<script></script>',
                'paymentPageUrl' => 'https://sandbox-cpp.iyzipay.com?token=cf-token',
                'tokenExpireTime' => 1800,
            ], Signature::CHECKOUT_FORM_INITIALIZE)),
            '*/payment/iyzipos/checkoutform/auth/ecom/detail' => Http::response($this->signed(
                $this->paymentResponse(['token' => 'cf-token', 'paymentStatus' => 'SUCCESS', 'signature' => null]),
                Signature::CHECKOUT_FORM_RESULT,
            )),
        ]);

        $user = $this->createCustomer();

        $checkout = $user->checkoutCharge(10050, 'Annual report', [
            'conversationId' => 'conv-cf',
            'success_url' => 'https://app.test/thanks',
        ]);

        $this->assertSame('https://sandbox-cpp.iyzipay.com?token=cf-token', $checkout->redirect()->getTargetUrl());

        $this->post(route('cashier.callback.checkout'), ['token' => 'cf-token'])
            ->assertRedirect('https://app.test/thanks?payment_id=22416032&success=1');

        Event::assertDispatched(PaymentSucceeded::class);
    }

    public function test_guest_checkout(): void
    {
        Http::fake(['*' => Http::response([
            'status' => 'success',
            'token' => 'guest-token',
            'checkoutFormContent' => '<script></script>',
        ])]);

        $checkout = Payments::checkout(5000, [
            'id' => 'guest-1',
            'name' => 'Ayşe',
            'surname' => 'Demir',
            'identityNumber' => '11111111111',
            'email' => 'ayse@example.com',
            'gsmNumber' => '+905350000001',
            'registrationAddress' => 'Kadıköy',
            'city' => 'Istanbul',
            'country' => 'Turkey',
        ], [
            'contactName' => 'Ayşe Demir',
            'address' => 'Kadıköy',
            'city' => 'Istanbul',
            'country' => 'Turkey',
        ]);

        $this->assertSame('guest-token', $checkout->token());
    }

    public function test_refunds(): void
    {
        Http::fake(['*/v2/payment/refund' => Http::response($this->signed([
            'status' => 'success',
            'conversationId' => 'conv-r',
            'paymentId' => '22416032',
            'price' => 25,
            'currency' => 'TRY',
        ], Signature::REFUND))]);

        $this->createCustomer()->refund('22416032', 2500, ['conversationId' => 'conv-r']);

        Http::assertSent(fn (Request $request) => $request['paymentId'] === '22416032' && $request['price'] === '25');
    }

    public function test_installments(): void
    {
        Http::fake(['*/payment/iyzipos/installment' => Http::response([
            'status' => 'success',
            'installmentDetails' => [['binNumber' => '552879', 'force3ds' => 0, 'installmentPrices' => []]],
        ])]);

        $details = \CashierIyzico\Cashier::installments(10000, '552879');

        $this->assertSame('552879', $details[0]['binNumber']);

        Http::assertSent(fn (Request $request) => $request['price'] === '100' && $request['binNumber'] === '552879');
    }
}
