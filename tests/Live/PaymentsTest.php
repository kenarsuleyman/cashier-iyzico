<?php

namespace CashierIyzico\Tests\Live;

use CashierIyzico\Cashier;
use CashierIyzico\Exceptions\IncompletePayment;
use CashierIyzico\Payments;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\Group;

#[Group('live')]
class PaymentsTest extends LiveTestCase
{
    public function test_authentication_and_bin_lookup(): void
    {
        $bin = Cashier::binCheck('55287900');

        $this->assertSame('success', $bin['status']);
        $this->assertSame('MASTER_CARD', $bin['cardAssociation']);
    }

    public function test_installments(): void
    {
        $details = Cashier::installments(10000, '55287900');

        $this->assertNotEmpty($details);
        $this->assertNotEmpty($details[0]['installmentPrices']);
        $this->assertArrayHasKey('force3ds', $details[0]);
    }

    public function test_charge_find_and_partial_refund(): void
    {
        $user = $this->createLiveCustomer();

        // Response signatures are verified against the real sandbox here.
        $payment = $user->charge(10050, $this->card(), ['description' => 'Live test']);

        $this->assertTrue($payment->isSucceeded());
        $this->assertSame(10050, $payment->rawAmount());
        $this->assertSame('0008', $payment->lastFour());

        $found = $user->findPayment($payment->id());
        $this->assertSame($payment->id(), $found->id());
        $this->assertSame(10050, $found->rawPaidAmount());

        $refund = $payment->refund(2500);

        $this->assertSame('success', $refund['status']);
        $this->assertSame(2500, Cashier::toMinorUnits($refund['price']));
    }

    public function test_same_day_cancel(): void
    {
        $payment = $this->createLiveCustomer()->charge(5000, $this->card());

        $cancel = $payment->cancel('BUYER_REQUEST', 'Live test cancel');

        $this->assertSame('success', $cancel['status']);
        $this->assertSame($payment->id(), (string) $cancel['paymentId']);
    }

    public function test_declined_card(): void
    {
        try {
            $this->createLiveCustomer()->charge(5000, $this->card(self::CARD_INSUFFICIENT_FUNDS));
            $this->fail('Expected the charge to be declined.');
        } catch (IncompletePayment $e) {
            $this->assertNotNull($e->errorCode);
            $this->assertNotEmpty($e->getMessage());
        }
    }

    public function test_threeds_initialize_returns_the_bank_page(): void
    {
        $challenge = $this->createLiveCustomer()->chargeWithThreeds(5000, $this->card(), [
            'success_url' => 'https://cashier-iyzico.test/thanks',
        ]);

        $this->assertNotNull($challenge->paymentId());
        $this->assertStringContainsStringIgnoringCase('<form', $challenge->html());
    }

    public function test_checkout_form_initialize(): void
    {
        $checkout = $this->createLiveCustomer()->checkoutCharge(5000, 'Live checkout');

        $this->assertNotEmpty($checkout->token());
        $this->assertStringContainsString('iyzipay', $checkout->content());
        $this->assertStringStartsWith('https://', $checkout->url());
    }

    public function test_guest_checkout_form_initialize(): void
    {
        $checkout = Payments::checkout(5000, [
            'id' => 'guest-'.uniqid(),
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

        $this->assertNotEmpty($checkout->token());
    }

    public function test_stored_cards(): void
    {
        $user = $this->createLiveCustomer();

        $card = $user->addPaymentMethod(Arr::except($this->card(), 'cvc') + ['cardAlias' => 'Live test']);

        $this->assertNotEmpty($user->fresh()->iyzico_card_user_key);
        $this->assertSame('0008', $user->fresh()->pm_last_four);

        $user = $user->fresh();
        $this->assertTrue($user->paymentMethods()->contains(fn ($stored) => $stored->token() === $card->token()));

        $payment = $user->charge(5000);
        $this->assertTrue($payment->isSucceeded());

        $user->deletePaymentMethod($card);

        $this->assertFalse($user->fresh()->paymentMethods()->contains(fn ($stored) => $stored->token() === $card->token()));
    }
}
