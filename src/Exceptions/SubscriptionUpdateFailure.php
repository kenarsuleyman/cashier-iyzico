<?php

namespace CashierIyzico\Exceptions;

use CashierIyzico\Subscription;
use Exception;

class SubscriptionUpdateFailure extends Exception
{
    public static function cannotResume(Subscription $subscription): static
    {
        return new static("Subscription [{$subscription->iyzico_id}] can only be resumed while it is on its grace period and has not been canceled at iyzico yet.");
    }

    public static function notPending(Subscription $subscription): static
    {
        return new static("Subscription [{$subscription->iyzico_id}] can only be activated while it is pending.");
    }

    public static function noFailedPayment(Subscription $subscription): static
    {
        return new static("Subscription [{$subscription->iyzico_id}] has no failed payment to retry.");
    }

    public static function ended(Subscription $subscription): static
    {
        return new static("Subscription [{$subscription->iyzico_id}] has ended and can no longer be updated.");
    }
}
