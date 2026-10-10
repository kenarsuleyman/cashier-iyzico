<?php

namespace CashierIyzico\Iyzico;

/**
 * Signature helpers for iyzico responses, 3DS callbacks and webhooks.
 *
 * @see .reference/iyzico-docs/tr/ek-servisler/imza-yanitinin-dogrulanmasi.md
 * @see .reference/iyzico-docs/tr/ek-servisler/webhook.md
 */
class Signature
{
    /**
     * Response field order per endpoint group. Fields are joined with ":".
     */
    public const PAYMENT = ['paymentId', 'currency', 'basketId', 'conversationId', 'paidPrice', 'price'];

    public const THREEDS_INITIALIZE = ['paymentId', 'conversationId'];

    public const CHECKOUT_FORM_INITIALIZE = ['conversationId', 'token'];

    public const CHECKOUT_FORM_RESULT = ['paymentStatus', 'paymentId', 'currency', 'basketId', 'conversationId', 'paidPrice', 'price', 'token'];

    public const REFUND = ['paymentId', 'price', 'currency', 'conversationId'];

    public const THREEDS_CALLBACK = ['conversationData', 'conversationId', 'mdStatus', 'paymentId', 'status'];

    public function __construct(protected string $secretKey)
    {
    }

    /**
     * Compute the signature of a response (or callback) for the given field order.
     */
    public function forResponse(array $data, array $fields): string
    {
        $values = array_map(function ($field) use ($data) {
            $value = $data[$field] ?? '';

            return in_array($field, ['price', 'paidPrice'], true) ? static::stripTrailingZeros($value) : (string) $value;
        }, $fields);

        return hash_hmac('sha256', implode(':', $values), $this->secretKey);
    }

    /**
     * Verify the "signature" field of a response for the given field order.
     */
    public function verifyResponse(array $data, array $fields): bool
    {
        if (! isset($data['signature']) || ! is_string($data['signature'])) {
            return false;
        }

        return hash_equals($this->forResponse($data, $fields), strtolower($data['signature']));
    }

    /**
     * Compute the expected X-IYZ-SIGNATURE-V3 header for a webhook payload.
     */
    public function forWebhook(array $payload, ?string $merchantId = null): string
    {
        if (static::isSubscriptionWebhook($payload)) {
            // merchantId + secretKey + eventType + subscriptionReferenceCode + orderReferenceCode + customerReferenceCode
            $message = ($merchantId ?? '')
                .$this->secretKey
                .($payload['iyziEventType'] ?? '')
                .($payload['subscriptionReferenceCode'] ?? '')
                .($payload['orderReferenceCode'] ?? '')
                .($payload['customerReferenceCode'] ?? '');
        } elseif (array_key_exists('token', $payload)) {
            // Hosted payment pages (checkout form, pay with iyzico).
            $message = $this->secretKey
                .($payload['iyziEventType'] ?? '')
                .($payload['iyziPaymentId'] ?? $payload['paymentId'] ?? '')
                .($payload['token'] ?? '')
                .($payload['paymentConversationId'] ?? '')
                .($payload['status'] ?? '');
        } else {
            // Direct format (non-3DS / 3DS API payments).
            $message = $this->secretKey
                .($payload['iyziEventType'] ?? '')
                .($payload['paymentId'] ?? $payload['iyziPaymentId'] ?? '')
                .($payload['paymentConversationId'] ?? '')
                .($payload['status'] ?? '');
        }

        return hash_hmac('sha256', $message, $this->secretKey);
    }

    public function verifyWebhook(array $payload, ?string $header, ?string $merchantId = null): bool
    {
        if (! is_string($header) || $header === '') {
            return false;
        }

        return hash_equals($this->forWebhook($payload, $merchantId), strtolower($header));
    }

    public static function isSubscriptionWebhook(array $payload): bool
    {
        return isset($payload['subscriptionReferenceCode'])
            || str_starts_with((string) ($payload['iyziEventType'] ?? ''), 'subscription.');
    }

    /**
     * Normalize a price the way iyzico does before signing: "10.50" => "10.5", "10.0" => "10".
     */
    public static function stripTrailingZeros(mixed $value): string
    {
        $value = is_float($value) ? rtrim(sprintf('%.8F', $value), '0') : (string) $value;

        if (str_contains($value, '.')) {
            $value = rtrim(rtrim($value, '0'), '.');
        }

        return $value;
    }
}
