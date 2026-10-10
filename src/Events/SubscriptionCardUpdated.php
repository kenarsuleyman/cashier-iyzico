<?php

namespace CashierIyzico\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Dispatched when the customer completed the iyzico card update form.
 */
class SubscriptionCardUpdated
{
    use Dispatchable, SerializesModels;

    public function __construct(public $owner, public ?\CashierIyzico\Subscription $subscription = null)
    {
    }
}
