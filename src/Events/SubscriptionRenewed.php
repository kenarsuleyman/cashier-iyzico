<?php

namespace CashierIyzico\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Dispatched when iyzico reports a successful recurring payment (subscription.order.success).
 */
class SubscriptionRenewed
{
    use Dispatchable, SerializesModels;

    public function __construct(public \CashierIyzico\Subscription $subscription, public array $payload)
    {
    }
}
