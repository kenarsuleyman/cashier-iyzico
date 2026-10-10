<?php

namespace CashierIyzico\Tests\Live;

use CashierCore\Billing\BillingRunner;
use CashierCore\Enums\DeclineType;
use CashierCore\Enums\SubscriptionStatus;
use CashierCore\Exceptions\IncompletePayment;
use CashierCore\Gateway\Data\Money;
use CashierCore\Gateway\Data\PaymentLookup;
use CashierIyzico\IyzicoGateway;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Group;

/**
 * The iyzico driver against the real sandbox, driven through the cashier-core engine.
 */
#[Group('live')]
class PaymentsTest extends LiveTestCase
{
    protected function gateway(): IyzicoGateway
    {
        return app(IyzicoGateway::class);
    }

    public function test_bin_and_installments(): void
    {
        $this->assertSame('MASTER_CARD', $this->gateway()->binCheck('55287900')['cardAssociation']);
        $this->assertNotEmpty($this->gateway()->installmentOptions(Money::of(10000, 'TRY'), '55287900')[0]['installmentPrices']);
    }

    public function test_saved_card_charge_lookup_and_partial_refund(): void
    {
        $user = $this->createLiveCustomer();

        $method = $user->addPaymentMethod($this->card(self::CARD_SUCCESS));
        $this->assertSame('0008', $method->last_four);
        $this->assertNotNull($user->cashierCustomer('iyzico')->reference);
        $this->assertCount(1, $this->gateway()->listCards($user->cashierCustomerProfile('iyzico')));

        // Response signatures are verified against the real sandbox.
        $payment = $user->charge(10050, options: ['description' => 'Live test']);
        $this->assertTrue($payment->isSucceeded());

        // Reconciliation path: look the payment up by our idempotency key (conversationId).
        $found = $this->gateway()->findPayment(PaymentLookup::byIdempotencyKey($payment->idempotency_key));
        $this->assertTrue($found->successful());
        $this->assertSame($payment->gateway_payment_id, $found->gatewayPaymentId);
        $this->assertNull($this->gateway()->findPayment(PaymentLookup::byIdempotencyKey('ck_never_sent_'.uniqid())));

        $refund = $payment->refund(2500);
        $this->assertTrue($refund->isSucceeded());

        $user->deletePaymentMethod($method);
        $this->assertSame([], $this->gateway()->listCards($user->cashierCustomerProfile('iyzico')));
    }

    public function test_declined_card_is_a_soft_decline(): void
    {
        $user = $this->createLiveCustomer();
        $user->addPaymentMethod($this->card(self::CARD_INSUFFICIENT_FUNDS));

        try {
            $user->charge(5000);
            $this->fail('Expected a decline.');
        } catch (IncompletePayment $e) {
            $this->assertSame('10051', $e->payment->failure_code);
            $this->assertSame(DeclineType::Soft, $e->payment->decline_type);
        }
    }

    public function test_subscription_is_renewed_by_the_billing_run_in_the_sandbox(): void
    {
        $user = $this->createLiveCustomer();
        $user->addPaymentMethod($this->card(self::CARD_SUCCESS));

        $subscription = $user->newSubscription('default', 'basic-monthly')->create();
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);

        // Upgrade mid-period and charge the prorated difference now.
        Carbon::setTestNow(now()->addDays(15));
        $subscription->swapAndInvoice('pro-monthly');
        $this->assertTrue($subscription->invoices()->first()->isPaid());

        // A month later the billing run charges the renewal with the saved card (NON3D, paymentGroup SUBSCRIPTION).
        Carbon::setTestNow($subscription->fresh()->current_period_end->copy()->addMinute());
        app(BillingRunner::class)->run();

        $renewal = $subscription->invoices()->first();
        $this->assertSame('subscription_cycle', $renewal->billing_reason);
        $this->assertTrue($renewal->isPaid());
        $this->assertSame(30000, $renewal->amount_paid);
        $this->assertSame(3, $subscription->payments()->where('status', 'succeeded')->count());
    }

    public function test_on_session_3ds_and_checkout_form_start(): void
    {
        $user = $this->createLiveCustomer();

        $threeds = $user->pay(5000, ['card' => $this->card(self::CARD_SUCCESS), 'save_card' => true]);
        $this->assertStringContainsStringIgnoringCase('<form', $threeds->toResponse(request())->getContent());

        $hosted = $user->pay(5000, ['description' => 'Hosted page']);
        $this->assertStringStartsWith('https://', $hosted->url());
    }
}
