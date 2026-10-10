<?php

namespace CashierIyzico\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Dispatched when a 3DS or checkout form payment completed successfully in the callback.
 */
class PaymentSucceeded
{
    use Dispatchable, SerializesModels;

    public function __construct(public \CashierIyzico\Payment $payment, public array $metadata = [])
    {
    }
}
