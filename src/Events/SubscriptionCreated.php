<?php

namespace CashierIyzico\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Dispatched when a subscription was created locally (direct start or checkout form callback).
 */
class SubscriptionCreated
{
    use Dispatchable, SerializesModels;

    public function __construct(public \CashierIyzico\Subscription $subscription)
    {
    }
}
