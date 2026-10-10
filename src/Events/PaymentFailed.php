<?php

namespace CashierIyzico\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Dispatched when a 3DS or checkout form payment failed in the callback.
 */
class PaymentFailed
{
    use Dispatchable, SerializesModels;

    public function __construct(public \CashierIyzico\Exceptions\IyzicoApiException $exception, public $owner = null, public array $metadata = [])
    {
    }
}
