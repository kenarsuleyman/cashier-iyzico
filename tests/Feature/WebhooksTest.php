<?php

namespace CashierIyzico\Tests\Feature;

use CashierIyzico\Events\SubscriptionPaymentFailed;
use CashierIyzico\Events\SubscriptionRenewed;
use CashierIyzico\Events\WebhookHandled;
use CashierIyzico\Events\WebhookReceived;
use CashierIyzico\SubscriptionStatus;
use CashierIyzico\Tests\TestCase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

class WebhooksTest extends TestCase
{
    protected function subscriptionPayload(string $event): array
    {
        return [
            'orderReferenceCode' => 'order-1',
            'customerReferenceCode' => 'customer-ref-1',
            'subscriptionReferenceCode' => 'sub-ref-1',
            'iyziReferenceCode' => 'iyzi-ref',
            'iyziEventType' => $event,
            'iyziEventTime' => 1758704403161,
        ];
    }

    protected function signature(array $payload): string
    {
        return hash_hmac(
            'sha256',
            '3404590'.'sandbox-secret-key'.$payload['iyziEventType'].$payload['subscriptionReferenceCode'].$payload['orderReferenceCode'].$payload['customerReferenceCode'],
            'sandbox-secret-key',
        );
    }

    protected function createSubscription(string $status = SubscriptionStatus::ACTIVE)
    {
        $user = $this->createCustomer(['iyzico_id' => 'customer-ref-1']);

        return $user->subscriptions()->create([
            'type' => 'default',
            'iyzico_id' => 'sub-ref-1',
            'iyzico_status' => $status,
            'iyzico_plan' => 'plan-monthly',
        ]);
    }

    public function test_successful_recurring_payments_mark_the_subscription_active(): void
    {
        Event::fake([SubscriptionRenewed::class, WebhookReceived::class, WebhookHandled::class]);
        Http::fake(['*' => Http::response(['status' => 'success', 'data' => ['items' => [[
            'referenceCode' => 'sub-ref-1',
            'subscriptionStatus' => 'ACTIVE',
            'orders' => [],
        ]]]])]);

        $subscription = $this->createSubscription(SubscriptionStatus::UNPAID);
        $payload = $this->subscriptionPayload('subscription.order.success');

        $this->postJson(route('cashier.webhook'), $payload, ['X-IYZ-SIGNATURE-V3' => $this->signature($payload)])
            ->assertOk();

        $this->assertSame(SubscriptionStatus::ACTIVE, $subscription->fresh()->iyzico_status);

        Event::assertDispatched(WebhookReceived::class);
        Event::assertDispatched(WebhookHandled::class);
        Event::assertDispatched(SubscriptionRenewed::class);
    }

    public function test_failed_recurring_payments_mark_the_subscription_unpaid(): void
    {
        Event::fake([SubscriptionPaymentFailed::class]);
        Http::fake(['*' => Http::response(['status' => 'failure', 'errorMessage' => 'down'], 500)]);

        $subscription = $this->createSubscription();
        $payload = $this->subscriptionPayload('subscription.order.failure');

        $this->postJson(route('cashier.webhook'), $payload, ['X-IYZ-SIGNATURE-V3' => $this->signature($payload)])
            ->assertOk();

        $this->assertSame(SubscriptionStatus::UNPAID, $subscription->fresh()->iyzico_status);
        $this->assertFalse($subscription->fresh()->active());

        Event::assertDispatched(SubscriptionPaymentFailed::class);
    }

    public function test_invalid_signatures_are_rejected(): void
    {
        $subscription = $this->createSubscription();
        $payload = $this->subscriptionPayload('subscription.order.failure');

        $this->postJson(route('cashier.webhook'), $payload, ['X-IYZ-SIGNATURE-V3' => str_repeat('a', 64)])
            ->assertForbidden();

        $this->postJson(route('cashier.webhook'), $payload)->assertForbidden();

        $this->assertSame(SubscriptionStatus::ACTIVE, $subscription->fresh()->iyzico_status);
    }

    public function test_verification_can_be_disabled(): void
    {
        config(['cashier.webhook.verify' => false]);
        Http::fake(['*' => Http::response(['status' => 'success', 'data' => ['items' => []]])]);

        $subscription = $this->createSubscription();

        $this->postJson(route('cashier.webhook'), $this->subscriptionPayload('subscription.order.failure'))->assertOk();

        $this->assertSame(SubscriptionStatus::UNPAID, $subscription->fresh()->iyzico_status);
    }

    public function test_payment_webhooks_without_handlers_are_acknowledged(): void
    {
        Event::fake([WebhookReceived::class, WebhookHandled::class]);

        $payload = [
            'paymentConversationId' => 'conv-1',
            'merchantId' => 3404590,
            'paymentId' => 28157248,
            'status' => 'SUCCESS',
            'iyziEventType' => 'API_AUTH',
            'iyziPaymentId' => 28157248,
        ];

        $signature = hash_hmac('sha256', 'sandbox-secret-key'.'API_AUTH'.'28157248'.'conv-1'.'SUCCESS', 'sandbox-secret-key');

        $this->postJson(route('cashier.webhook'), $payload, ['X-IYZ-SIGNATURE-V3' => $signature])->assertOk();

        Event::assertDispatched(WebhookReceived::class);
        Event::assertNotDispatched(WebhookHandled::class);
    }
}
