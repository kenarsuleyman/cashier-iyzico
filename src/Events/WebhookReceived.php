<?php

namespace CashierIyzico\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Dispatched for every incoming iyzico webhook, before it is handled.
 */
class WebhookReceived
{
    use Dispatchable, SerializesModels;

    public function __construct(public array $payload)
    {
    }
}
