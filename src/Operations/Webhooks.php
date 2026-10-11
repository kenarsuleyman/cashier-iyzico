<?php

namespace CashierIyzico\Operations;

use CashierCore\Enums\WebhookType;
use CashierCore\Exceptions\InvalidSignature;
use CashierCore\Gateway\Data\WebhookEvent;
use CashierIyzico\Api\Signature;
use CashierIyzico\IyzicoConfig;
use Illuminate\Http\Request;

/**
 * Payment notifications, verified with X-IYZ-SIGNATURE-V3 (enabled per account by iyzico).
 */
final class Webhooks
{
    public function __construct(private IyzicoConfig $config, private Signature $signature)
    {
    }

    public function parse(Request $request): WebhookEvent
    {
        $payload = json_decode($request->getContent(), true);

        if (! is_array($payload)) {
            throw InvalidSignature::webhook('iyzico');
        }

        if ($this->config->verifyWebhooks && ! $this->signature->verifyWebhook($payload, $request->header('X-IYZ-SIGNATURE-V3'), $this->config->merchantId)) {
            throw InvalidSignature::webhook('iyzico');
        }

        $event = (string) ($payload['iyziEventType'] ?? '');
        $status = (string) ($payload['status'] ?? '');

        $type = match (true) {
            Signature::isSubscriptionWebhook($payload) => WebhookType::Other,
            $status === 'SUCCESS' && ! str_contains($event, 'CALLBACK') && ! str_starts_with($event, 'INIT') => WebhookType::PaymentSucceeded,
            $status === 'FAILURE' => WebhookType::PaymentFailed,
            default => WebhookType::Other,
        };

        $paymentId = $payload['iyziPaymentId'] ?? $payload['paymentId'] ?? null;

        return new WebhookEvent($type, $paymentId !== null ? (string) $paymentId : null, $payload['paymentConversationId'] ?? null, null, $payload);
    }
}
