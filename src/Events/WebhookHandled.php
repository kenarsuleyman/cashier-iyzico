<?php

namespace CashierIyzico\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Dispatched after an iyzico webhook was handled by a controller method.
 */
class WebhookHandled
{
    use Dispatchable, SerializesModels;

    public function __construct(public array $payload)
    {
    }
}
