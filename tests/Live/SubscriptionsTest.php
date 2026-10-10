<?php

namespace CashierIyzico\Tests\Live;

use CashierIyzico\Cashier;
use CashierIyzico\Exceptions\IyzicoApiException;
use CashierIyzico\Subscription;
use CashierIyzico\SubscriptionStatus;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Group;

/**
 * Requires the subscription add-on to be enabled for the sandbox account
 * (entegrasyon@iyzico.com). Products and plans are created per test and removed afterwards.
 */
#[Group('live')]
class SubscriptionsTest extends LiveTestCase
{
    protected ?string $product = null;

    /** @var array<string, string> */
    protected array $plans = [];

    /** @var array<int, \CashierIyzico\Subscription> */
    protected array $subscriptions = [];

    protected function setUp(): void
    {
        parent::setUp();

        try {
            $this->product = Cashier::iyzico()->post('/v2/subscription/products', [
                'conversationId' => Cashier::conversationId(),
                'name' => 'cashier-iyzico live '.uniqid(),
                'description' => 'Created by the cashier-iyzico live test suite',
            ])['data']['referenceCode'];
        } catch (IyzicoApiException $e) {
            $this->markTestSkipped('Could not create a subscription product; is the subscription add-on enabled for this sandbox account? '.$e->getMessage());
        }

        $this->plans['basic'] = $this->createPlan('Basic', '10');
        $this->plans['pro'] = $this->createPlan('Pro', '20');
        $this->plans['trial'] = $this->createPlan('Trial', '15', ['trialPeriodDays' => 7]);
    }

    protected function tearDown(): void
    {
        foreach ($this->subscriptions as $subscription) {
            rescue(fn () => $subscription->fresh()?->canceledAtIyzico() ?: $subscription->fresh()?->cancelNow(), report: false);
        }

        foreach ($this->plans as $plan) {
            rescue(fn () => Cashier::iyzico()->delete("/v2/subscription/pricing-plans/{$plan}"), report: false);
        }

        if ($this->product) {
            rescue(fn () => Cashier::iyzico()->delete("/v2/subscription/products/{$this->product}"), report: false);
        }

        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function createPlan(string $name, string $price, array $attributes = []): string
    {
        return Cashier::iyzico()->post("/v2/subscription/products/{$this->product}/pricing-plans", array_merge([
            'conversationId' => Cashier::conversationId(),
            'name' => $name.' '.uniqid(),
            'price' => $price,
            'currencyCode' => 'TRY',
            'paymentInterval' => 'MONTHLY',
            'paymentIntervalCount' => 1,
            'planPaymentType' => 'RECURRING',
        ], $attributes))['data']['referenceCode'];
    }

    protected function track(Subscription $subscription): Subscription
    {
        return $this->subscriptions[] = $subscription;
    }

    public function test_subscription_lifecycle(): void
    {
        $user = $this->createLiveCustomer();

        $subscription = $this->track($user->newSubscription('default', $this->plans['basic'])->create($this->card()));

        $this->assertSame(SubscriptionStatus::ACTIVE, $subscription->iyzico_status);
        $this->assertNotNull($user->fresh()->iyzico_id);
        $this->assertTrue($user->fresh()->subscribed('default', $this->plans['basic']));

        // Periods come from the subscription orders.
        $subscription->syncIyzicoStatus();
        $this->assertNotNull($subscription->current_period_ends_at);
        $this->assertTrue($subscription->current_period_ends_at->isFuture());

        // Customer details can be pushed to iyzico.
        $customer = $user->fresh()->syncIyzicoCustomerDetails();
        $this->assertSame($user->email, $customer['email']);

        // The card update form can be initialized for the subscription.
        $this->assertNotEmpty($subscription->updateCard()->token());

        // Plan change: iyzico issues a new subscription reference code.
        $oldReference = $subscription->iyzico_id;
        $subscription->swap($this->plans['pro']);

        $this->assertNotSame($oldReference, $subscription->iyzico_id);
        $this->assertSame($this->plans['pro'], $subscription->asIyzicoSubscription()['pricingPlanReferenceCode']);

        // cancel() only cancels locally until shortly before the period ends...
        $subscription->cancel();
        $this->assertTrue($subscription->onGracePeriod());
        $this->assertFalse($subscription->canceledAtIyzico());

        // ...then cashier:sync cancels it at iyzico.
        Carbon::setTestNow($subscription->ends_at->copy()->subHour());
        $this->artisan('cashier:sync')->assertSuccessful();

        $subscription->refresh();
        $this->assertSame(SubscriptionStatus::CANCELED, $subscription->iyzico_status);
        $this->assertSame(SubscriptionStatus::CANCELED, $subscription->asIyzicoSubscription()['subscriptionStatus']);
        $this->assertTrue($subscription->onGracePeriod());
    }

    public function test_plan_trial(): void
    {
        $subscription = $this->track(
            $this->createLiveCustomer()->newSubscription('default', $this->plans['trial'])->create($this->card())
        );

        $this->assertTrue($subscription->onTrial());
        $this->assertEqualsWithDelta(7, now()->diffInDays($subscription->trial_ends_at), 1);
    }

    public function test_pending_subscription_activation_and_existing_customer(): void
    {
        $user = $this->createLiveCustomer();

        $subscription = $this->track($user->newSubscription('default', $this->plans['basic'])->pending()->create($this->card()));

        $this->assertTrue($subscription->pending());

        $subscription->activate();

        $this->assertSame(SubscriptionStatus::ACTIVE, $subscription->asIyzicoSubscription()['subscriptionStatus']);

        // With an active subscription, more can be started without card details.
        $addon = $this->track($user->fresh()->newSubscription('addon', $this->plans['pro'])->add());

        $this->assertSame(SubscriptionStatus::ACTIVE, $addon->iyzico_status);
        $this->assertSame($user->fresh()->iyzico_id, $addon->asIyzicoSubscription()['customerReferenceCode']);
    }

    public function test_cancel_now(): void
    {
        $subscription = $this->track(
            $this->createLiveCustomer()->newSubscription('default', $this->plans['basic'])->create($this->card())
        );

        $subscription->cancelNow();

        $this->assertTrue($subscription->ended());
        $this->assertSame(SubscriptionStatus::CANCELED, $subscription->asIyzicoSubscription()['subscriptionStatus']);
    }

    public function test_subscription_checkout_form_initialize(): void
    {
        $checkout = $this->createLiveCustomer()->newSubscription('default', $this->plans['basic'])->checkout();

        $this->assertNotEmpty($checkout->token());
        $this->assertStringContainsString('iyzipay', $checkout->content());
    }

    public function test_plans_command_lists_the_test_product(): void
    {
        $this->artisan('cashier:plans')
            ->expectsOutputToContain($this->product)
            ->assertSuccessful();
    }
}
