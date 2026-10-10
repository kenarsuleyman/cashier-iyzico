<?php

namespace CashierIyzico\Tests\Feature;

use CashierIyzico\Events\SubscriptionCreated;
use CashierIyzico\Exceptions\InvalidCustomer;
use CashierIyzico\Exceptions\SubscriptionUpdateFailure;
use CashierIyzico\SubscriptionStatus;
use CashierIyzico\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

class SubscriptionsTest extends TestCase
{
    protected const CARD = [
        'cardHolderName' => 'Ahmet Yilmaz',
        'cardNumber' => '5528790000000008',
        'expireMonth' => '12',
        'expireYear' => '2030',
        'cvc' => '123',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-10 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function initializeResponse(array $data = []): array
    {
        return [
            'status' => 'success',
            'systemTime' => 1760097600000,
            'data' => array_merge([
                'referenceCode' => 'sub-ref-1',
                'parentReferenceCode' => 'parent-ref-1',
                'customerReferenceCode' => 'customer-ref-1',
                'pricingPlanReferenceCode' => 'plan-monthly',
                'subscriptionStatus' => 'ACTIVE',
                'createdDate' => 1760097600000,
                'startDate' => 1760097600000,
            ], $data),
        ];
    }

    /**
     * Shape of GET /v2/subscription/subscriptions/{ref} as returned by the sandbox (subscription directly under "data").
     */
    protected function detailsResponse(array $item = []): array
    {
        return [
            'status' => 'success',
            'data' => array_merge([
                'referenceCode' => 'sub-ref-1',
                'pricingPlanReferenceCode' => 'plan-monthly',
                'customerReferenceCode' => 'customer-ref-1',
                'subscriptionStatus' => 'ACTIVE',
                'orders' => [
                    [
                        'referenceCode' => 'order-2',
                        'startPeriod' => Carbon::parse('2026-11-01')->getTimestampMs(),
                        'endPeriod' => Carbon::parse('2026-12-01')->getTimestampMs(),
                        'orderStatus' => 'WAITING',
                    ],
                    [
                        'referenceCode' => 'order-1',
                        'startPeriod' => Carbon::parse('2026-10-01')->getTimestampMs(),
                        'endPeriod' => Carbon::parse('2026-11-01')->getTimestampMs(),
                        'orderStatus' => 'SUCCESS',
                    ],
                ],
            ], $item),
        ];
    }

    public function test_details_in_the_documented_paginated_shape_are_also_understood(): void
    {
        Http::fake(['*' => Http::response(['status' => 'success', 'data' => ['totalCount' => 1, 'items' => [
            ['referenceCode' => 'sub-ref-1', 'subscriptionStatus' => 'UNPAID'],
        ]]])]);

        $subscription = $this->createCustomer()->subscriptions()->create([
            'type' => 'default', 'iyzico_id' => 'sub-ref-1', 'iyzico_status' => 'ACTIVE',
        ]);

        $this->assertSame('UNPAID', $subscription->asIyzicoSubscription()['subscriptionStatus']);
    }

    public function test_subscriptions_can_be_created_with_a_card(): void
    {
        Event::fake([SubscriptionCreated::class]);
        Http::fake([
            '*/v2/subscription/initialize' => Http::response($this->initializeResponse()),
            '*/v2/subscription/subscriptions/sub-ref-1' => Http::response($this->detailsResponse()),
        ]);

        $user = $this->createCustomer();

        $subscription = $user->newSubscription('default', 'plan-monthly')->create(self::CARD);

        $this->assertSame('sub-ref-1', $subscription->iyzico_id);
        $this->assertSame(SubscriptionStatus::ACTIVE, $subscription->iyzico_status);
        // The billing period is fetched right after creation.
        $this->assertSame('2026-11-01', $subscription->current_period_ends_at->toDateString());
        $this->assertSame('customer-ref-1', $user->fresh()->iyzico_id);
        $this->assertSame('0008', $user->fresh()->pm_last_four);

        $user = $user->fresh();
        $this->assertTrue($user->subscribed());
        $this->assertTrue($user->subscribed('default', 'plan-monthly'));
        $this->assertFalse($user->subscribed('default', 'plan-yearly'));
        $this->assertTrue($user->subscribedToPlan('plan-monthly'));
        $this->assertTrue($user->onPlan('plan-monthly'));
        $this->assertFalse($user->subscribed('swimming'));

        Event::assertDispatched(SubscriptionCreated::class);

        Http::assertSent(function (Request $request) {
            if (! str_ends_with($request->url(), '/v2/subscription/initialize')) {
                return false;
            }

            $this->assertSame('plan-monthly', $request['pricingPlanReferenceCode']);
            $this->assertSame('ACTIVE', $request['subscriptionInitialStatus']);
            $this->assertSame('Ahmet', $request['customer']['name']);
            $this->assertSame('Yılmaz', $request['customer']['surname']);
            $this->assertSame('+905350000000', $request['customer']['gsmNumber']);
            $this->assertSame('Istanbul', $request['customer']['billingAddress']['city']);
            $this->assertSame('5528790000000008', $request['paymentCard']['cardNumber']);

            return true;
        });
    }

    public function test_plan_trials_are_stored(): void
    {
        Http::fake(['*/v2/subscription/initialize' => Http::response($this->initializeResponse([
            'trialDays' => 7,
            'trialStartDate' => Carbon::now()->getTimestampMs(),
            'trialEndDate' => Carbon::now()->addDays(7)->getTimestampMs(),
        ]))]);

        $user = $this->createCustomer();

        $subscription = $user->newSubscription('default', 'plan-monthly')->create(self::CARD);

        $this->assertTrue($subscription->onTrial());
        $this->assertTrue($user->fresh()->onTrial('default'));
        $this->assertSame('2026-10-17', $subscription->trial_ends_at->toDateString());
        $this->assertFalse($subscription->recurring());
    }

    public function test_generic_trials(): void
    {
        $user = $this->createCustomer(['trial_ends_at' => Carbon::now()->addDays(14)]);

        $this->assertTrue($user->onTrial());
        $this->assertTrue($user->onGenericTrial());
        $this->assertFalse($user->subscribed());
        $this->assertSame('2026-10-24', $user->trialEndsAt()->toDateString());
    }

    public function test_missing_customer_details_are_rejected_before_calling_iyzico(): void
    {
        Http::fake();

        $user = $this->createCustomer(['phone' => null]);

        $this->expectException(InvalidCustomer::class);

        try {
            $user->newSubscription('default', 'plan-monthly')->create(self::CARD);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_subscriptions_for_existing_customers_use_the_customer_reference(): void
    {
        Http::fake(['*/v2/subscription/initialize/with-customer' => Http::response($this->initializeResponse(['referenceCode' => 'sub-ref-2']))]);

        $user = $this->createCustomer(['iyzico_id' => 'customer-ref-1']);

        $subscription = $user->newSubscription('addon', 'plan-addon')->pending()->add();

        $this->assertSame('sub-ref-2', $subscription->iyzico_id);
        $this->assertSame('addon', $subscription->type);

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/initialize/with-customer')
            && $request['customerReferenceCode'] === 'customer-ref-1'
            && $request['subscriptionInitialStatus'] === 'PENDING');
    }

    public function test_subscription_checkout_creates_the_subscription_in_the_callback(): void
    {
        Http::fake([
            '*/v2/subscription/checkoutform/initialize' => Http::response([
                'status' => 'success',
                'token' => 'cf-token-1',
                'checkoutFormContent' => '<script>/* iyzico */</script>',
                'tokenExpireTime' => 1800,
            ]),
            '*/v2/subscription/checkoutform/cf-token-1' => Http::response($this->initializeResponse()),
        ]);

        $user = $this->createCustomer();

        $checkout = $user->newSubscription('default', 'plan-monthly')->checkout([
            'success_url' => 'https://app.test/billing',
        ]);

        $this->assertSame('cf-token-1', $checkout->token());

        $response = $checkout->toResponse(request());
        $this->assertStringContainsString('iyzipay-checkout-form', $response->getContent());
        $this->assertStringContainsString('<script>/* iyzico */</script>', $response->getContent());

        $this->post(route('cashier.callback.subscription'), ['token' => 'cf-token-1'])
            ->assertRedirect('https://app.test/billing?subscription_id=sub-ref-1&success=1');

        $this->assertTrue($user->fresh()->subscribed());
        $this->assertSame('customer-ref-1', $user->fresh()->iyzico_id);

        // The token can only be used once.
        $this->post(route('cashier.callback.subscription'), ['token' => 'cf-token-1'])->assertNotFound();
    }

    public function test_unknown_callback_tokens_are_rejected(): void
    {
        Http::fake();

        $this->post(route('cashier.callback.subscription'), ['token' => 'forged'])->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_cancel_keeps_the_subscription_until_the_period_ends_and_can_resume(): void
    {
        Http::fake([
            '*/v2/subscription/initialize' => Http::response($this->initializeResponse()),
            '*/v2/subscription/subscriptions/sub-ref-1' => Http::response($this->detailsResponse()),
        ]);

        $user = $this->createCustomer();
        $subscription = $user->newSubscription('default', 'plan-monthly')->create(self::CARD);

        $subscription->cancel();

        $this->assertSame('2026-11-01', $subscription->ends_at->toDateString());
        $this->assertTrue($subscription->onGracePeriod());
        $this->assertTrue($subscription->active());
        $this->assertTrue($subscription->valid());
        $this->assertFalse($subscription->ended());
        $this->assertSame(SubscriptionStatus::ACTIVE, $subscription->iyzico_status);

        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/cancel'));

        $subscription->resume();

        $this->assertNull($subscription->fresh()->ends_at);
    }

    public function test_sync_command_cancels_at_iyzico_shortly_before_the_period_ends(): void
    {
        Http::fake([
            '*/v2/subscription/initialize' => Http::response($this->initializeResponse()),
            '*/v2/subscription/subscriptions/sub-ref-1/cancel' => Http::response(['status' => 'success']),
            '*/v2/subscription/subscriptions/sub-ref-1' => Http::response($this->detailsResponse()),
        ]);

        $user = $this->createCustomer();
        $subscription = $user->newSubscription('default', 'plan-monthly')->create(self::CARD);
        $subscription->cancel();

        $this->artisan('cashier:sync')->assertSuccessful();
        $this->assertSame(SubscriptionStatus::ACTIVE, $subscription->fresh()->iyzico_status);

        Carbon::setTestNow('2026-10-31 13:00:00');

        $this->artisan('cashier:sync')->assertSuccessful();

        $subscription = $subscription->fresh();
        $this->assertSame(SubscriptionStatus::CANCELED, $subscription->iyzico_status);
        $this->assertTrue($subscription->onGracePeriod());
        $this->assertTrue($subscription->valid());

        $this->expectException(SubscriptionUpdateFailure::class);
        $subscription->resume();
    }

    public function test_cancel_now(): void
    {
        Http::fake([
            '*/v2/subscription/initialize' => Http::response($this->initializeResponse()),
            '*/v2/subscription/subscriptions/sub-ref-1/cancel' => Http::response(['status' => 'success']),
        ]);

        $user = $this->createCustomer();
        $subscription = $user->newSubscription('default', 'plan-monthly')->create(self::CARD);

        $subscription->cancelNow();

        $this->assertTrue($subscription->ended());
        $this->assertFalse($subscription->valid());
        $this->assertFalse($user->fresh()->subscribed());
    }

    public function test_swap_follows_the_new_subscription_reference(): void
    {
        Http::fake([
            '*/v2/subscription/initialize' => Http::response($this->initializeResponse()),
            '*/v2/subscription/subscriptions/sub-ref-1/upgrade' => Http::response($this->initializeResponse([
                'referenceCode' => 'sub-ref-upgraded',
                'parentReferenceCode' => 'sub-ref-1',
                'pricingPlanReferenceCode' => 'plan-monthly-pro',
            ])),
        ]);

        $user = $this->createCustomer();
        $subscription = $user->newSubscription('default', 'plan-monthly')->create(self::CARD);

        $subscription->swap('plan-monthly-pro');

        $this->assertSame('sub-ref-upgraded', $subscription->fresh()->iyzico_id);
        $this->assertSame('plan-monthly-pro', $subscription->fresh()->iyzico_plan);

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/upgrade')
            && $request['newPricingPlanReferenceCode'] === 'plan-monthly-pro'
            && $request['upgradePeriod'] === 'NOW');
    }

    public function test_pending_subscriptions_can_be_activated(): void
    {
        Http::fake([
            '*/v2/subscription/initialize' => Http::response($this->initializeResponse(['subscriptionStatus' => 'PENDING'])),
            '*/v2/subscription/subscriptions/sub-ref-1/activate' => Http::response(['status' => 'success']),
        ]);

        $user = $this->createCustomer();
        $subscription = $user->newSubscription('default', 'plan-monthly')->pending()->create(self::CARD);

        $this->assertTrue($subscription->pending());
        $this->assertFalse($subscription->active());

        $subscription->activate();

        $this->assertTrue($subscription->active());
    }

    public function test_failed_payments_can_be_retried(): void
    {
        Http::fake([
            '*/v2/subscription/initialize' => Http::response($this->initializeResponse()),
            '*/v2/subscription/operation/retry' => Http::response(['status' => 'success']),
            '*/v2/subscription/subscriptions/sub-ref-1' => Http::sequence()
                ->push($this->detailsResponse())
                ->push($this->detailsResponse(['subscriptionStatus' => 'UNPAID', 'orders' => [[
                    'referenceCode' => 'order-failed',
                    'startPeriod' => Carbon::parse('2026-10-01')->getTimestampMs(),
                    'endPeriod' => Carbon::parse('2026-11-01')->getTimestampMs(),
                    'orderStatus' => 'FAILED',
                ]]]))
                ->push($this->detailsResponse()),
        ]);

        $user = $this->createCustomer();
        $subscription = $user->newSubscription('default', 'plan-monthly')->create(self::CARD);
        $subscription->forceFill(['iyzico_status' => SubscriptionStatus::UNPAID])->save();

        $this->assertFalse($subscription->active());
        $this->assertTrue($user->fresh()->hasIncompletePayment());

        $subscription->retryPayment();

        $this->assertSame(SubscriptionStatus::ACTIVE, $subscription->fresh()->iyzico_status);

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/operation/retry')
            && $request['referenceCode'] === 'order-failed');
    }

    public function test_sync_refreshes_status_changes_made_outside_cashier(): void
    {
        Http::fake([
            '*/v2/subscription/initialize' => Http::response($this->initializeResponse()),
            '*/v2/subscription/subscriptions/sub-ref-1' => Http::response($this->detailsResponse(['subscriptionStatus' => 'CANCELED'])),
        ]);

        $user = $this->createCustomer();
        $user->newSubscription('default', 'plan-monthly')->create(self::CARD);

        $this->artisan('cashier:sync')->assertSuccessful();

        $subscription = $user->subscriptions()->first();
        $this->assertSame(SubscriptionStatus::CANCELED, $subscription->iyzico_status);
        $this->assertTrue($subscription->ended());
    }

    public function test_card_update_form(): void
    {
        Http::fake([
            '*/v2/subscription/card-update/checkoutform/initialize' => Http::response([
                'status' => 'success',
                'token' => 'card-token-1',
                'checkoutFormContent' => '<script></script>',
                'tokenExpireTime' => 1800,
            ]),
        ]);

        $user = $this->createCustomer(['iyzico_id' => 'customer-ref-1']);

        $checkout = $user->updateSubscriptionCard(['success_url' => 'https://app.test/billing']);

        $this->assertSame('card-token-1', $checkout->token());

        Http::assertSent(fn (Request $request) => $request['customerReferenceCode'] === 'customer-ref-1'
            && str_ends_with($request['callbackUrl'], '/iyzico/callback/card-update'));

        $this->post(route('cashier.callback.card-update'), ['token' => 'card-token-1'])
            ->assertRedirect('https://app.test/billing?success=1');
    }
}
