<?php

namespace CashierIyzico;

use CashierIyzico\Exceptions\IncompletePayment;
use CashierIyzico\Exceptions\InvalidSignature;
use CashierIyzico\Iyzico\CallbackState;
use CashierIyzico\Iyzico\PaymentPayload;
use CashierIyzico\Iyzico\Signature;

/**
 * One-off payment flows shared by billable models and guest checkouts.
 *
 * Amounts are always in minor units (kuruş / cents).
 */
class Payments
{
    /**
     * Charge a card directly without 3D Secure (/payment/auth).
     *
     * @param  array  $paymentCard  Raw card fields, or ["cardUserKey" => ..., "cardToken" => ...] for a stored card.
     *
     * @throws \CashierIyzico\Exceptions\IncompletePayment when iyzico declines the charge.
     */
    public static function charge(int $amount, array $paymentCard, array $buyer, ?array $billingAddress, array $options = [], $owner = null): Payment
    {
        $payload = PaymentPayload::make($amount, $buyer, $billingAddress, $options);
        $payload['paymentCard'] = $paymentCard;

        $response = static::send('/payment/auth', $payload);

        static::assertSignature($response, Signature::PAYMENT, '/payment/auth');

        $payment = new Payment($response, $owner);

        if (! $payment->isSucceeded()) {
            throw IncompletePayment::failed($payment);
        }

        return $payment;
    }

    /**
     * Start a 3D Secure payment. Return the challenge from your controller to send the customer to their bank.
     *
     * Options: success_url, failure_url (where Cashier redirects after the callback) plus any charge option.
     */
    public static function chargeWithThreeds(int $amount, array $paymentCard, array $buyer, ?array $billingAddress, array $options = [], $owner = null): ThreeDsChallenge
    {
        $payload = PaymentPayload::make($amount, $buyer, $billingAddress, $options + [
            'callbackUrl' => route('cashier.callback.3ds'),
        ]);
        $payload['paymentCard'] = $paymentCard;

        $response = Cashier::iyzico()->post('/payment/3dsecure/initialize', $payload);

        static::assertSignature($response, Signature::THREEDS_INITIALIZE, '/payment/3dsecure/initialize');

        CallbackState::put('3ds', $payload['conversationId'], [
            'paidPrice' => $payload['paidPrice'],
            'basketId' => $payload['basketId'],
            'currency' => $payload['currency'],
            'owner' => CallbackState::owner($owner),
            'success_url' => $options['success_url'] ?? null,
            'failure_url' => $options['failure_url'] ?? $options['cancel_url'] ?? null,
            'metadata' => $options['metadata'] ?? [],
        ]);

        return new ThreeDsChallenge($response);
    }

    /**
     * Complete a 3D Secure payment from the data iyzico posted to the callback URL.
     *
     * @throws \CashierIyzico\Exceptions\IncompletePayment
     * @throws \CashierIyzico\Exceptions\InvalidSignature
     */
    public static function completeThreeds(array $callback, array $state): Payment
    {
        if (config('cashier.verify_response_signatures') && isset($callback['signature'])
            && ! Cashier::signature()->verifyResponse($callback, Signature::THREEDS_CALLBACK)) {
            throw InvalidSignature::forCallback();
        }

        if (($callback['status'] ?? null) !== 'success' || (string) ($callback['mdStatus'] ?? '') !== '1') {
            throw IncompletePayment::threedsFailed($callback);
        }

        // 3DS v2 completion: paidPrice, basketId and currency must match the initialize request.
        $response = static::send('/payment/v2/3dsecure/auth', [
            'paymentId' => (string) $callback['paymentId'],
            'conversationId' => $callback['conversationId'] ?? Cashier::conversationId(),
            'paidPrice' => $state['paidPrice'],
            'basketId' => $state['basketId'],
            'currency' => $state['currency'],
        ]);

        static::assertSignature($response, Signature::PAYMENT, '/payment/v2/3dsecure/auth');

        $payment = new Payment($response, CallbackState::resolveOwner($state['owner'] ?? null));

        if (! $payment->isSucceeded()) {
            throw IncompletePayment::failed($payment);
        }

        return $payment;
    }

    /**
     * Initialize an iyzico hosted checkout form for a one-off payment.
     *
     * Options: success_url, failure_url, enabledInstallments plus any charge option.
     */
    public static function checkout(int $amount, array $buyer, ?array $billingAddress, array $options = [], $owner = null): Checkout
    {
        $payload = PaymentPayload::make($amount, $buyer, $billingAddress, $options + [
            'callbackUrl' => route('cashier.callback.checkout'),
        ]);

        $response = Cashier::iyzico()->post('/payment/iyzipos/checkoutform/initialize/auth/ecom', $payload);

        static::assertSignature($response, Signature::CHECKOUT_FORM_INITIALIZE, '/payment/iyzipos/checkoutform/initialize/auth/ecom');

        CallbackState::put('checkout', $response['token'], [
            'owner' => CallbackState::owner($owner),
            'success_url' => $options['success_url'] ?? null,
            'failure_url' => $options['failure_url'] ?? $options['cancel_url'] ?? null,
            'metadata' => $options['metadata'] ?? [],
        ], (int) ($response['tokenExpireTime'] ?? 1800) + 600);

        return new Checkout($response);
    }

    /**
     * Retrieve the result of a checkout form by its token.
     */
    public static function retrieveCheckout(string $token, $owner = null): Payment
    {
        $response = static::send('/payment/iyzipos/checkoutform/auth/ecom/detail', [
            'conversationId' => Cashier::conversationId(),
            'token' => $token,
        ]);

        static::assertSignature($response, Signature::CHECKOUT_FORM_RESULT, '/payment/iyzipos/checkoutform/auth/ecom/detail');

        return new Payment($response, $owner);
    }

    /**
     * Retrieve a payment by its iyzico payment ID.
     */
    public static function find(string $paymentId, $owner = null): Payment
    {
        $response = Cashier::iyzico()->post('/payment/detail', [
            'conversationId' => Cashier::conversationId(),
            'paymentId' => $paymentId,
        ]);

        static::assertSignature($response, Signature::PAYMENT, '/payment/detail');

        return new Payment($response, $owner);
    }

    /**
     * Refund a payment by amount (/v2/payment/refund). Refunds are allowed for 365 days and may be partial.
     */
    public static function refund(string $paymentId, int $amount, array $options = []): array
    {
        $response = Cashier::iyzico()->post('/v2/payment/refund', array_filter([
            'conversationId' => $options['conversationId'] ?? Cashier::conversationId(),
            'paymentId' => $paymentId,
            'price' => Cashier::toDecimal($amount),
            'currency' => strtoupper($options['currency'] ?? config('cashier.currency')),
            'ip' => $options['ip'] ?? request()?->ip(),
        ], fn ($value) => ! is_null($value)));

        static::assertSignature($response, Signature::REFUND, '/v2/payment/refund');

        return $response;
    }

    /**
     * Cancel (void) a payment. Only possible on the day of the payment, for the full amount.
     *
     * @param  string  $reason  OTHER, FRAUD, BUYER_REQUEST or DOUBLE_PAYMENT
     */
    public static function cancel(string $paymentId, string $reason = 'OTHER', ?string $description = null): array
    {
        return Cashier::iyzico()->post('/payment/cancel', array_filter([
            'conversationId' => Cashier::conversationId(),
            'paymentId' => $paymentId,
            'reason' => $reason,
            'description' => $description,
            'ip' => request()?->ip(),
        ], fn ($value) => ! is_null($value)));
    }

    /**
     * Send a payment request, converting declines into IncompletePayment exceptions.
     */
    protected static function send(string $path, array $payload): array
    {
        try {
            return Cashier::iyzico()->post($path, $payload);
        } catch (Exceptions\IyzicoApiException $e) {
            throw IncompletePayment::fromApiException($e);
        }
    }

    /**
     * @throws \CashierIyzico\Exceptions\InvalidSignature
     */
    public static function assertSignature(array $response, array $fields, string $endpoint): void
    {
        if (! config('cashier.verify_response_signatures') || ! isset($response['signature'])) {
            return;
        }

        if (! Cashier::signature()->verifyResponse($response, $fields)) {
            throw InvalidSignature::forResponse($endpoint);
        }
    }
}
