<?php

namespace CashierIyzico\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Dispatched when iyzico reports a failed recurring payment (subscription.order.failure). Use $subscription->retryPayment() within 160 days.
 */
class SubscriptionPaymentFailed
{
    use Dispatchable, SerializesModels;

    public function __construct(public \CashierIyzico\Subscription $subscription, public array $payload)
    {
    }
}
