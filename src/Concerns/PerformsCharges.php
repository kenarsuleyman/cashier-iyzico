<?php

namespace CashierIyzico\Concerns;

use CashierIyzico\Checkout;
use CashierIyzico\Exceptions\InvalidCustomer;
use CashierIyzico\Payment;
use CashierIyzico\PaymentMethod;
use CashierIyzico\Payments;
use CashierIyzico\ThreeDsChallenge;

trait PerformsCharges
{
    /**
     * Charge the billable without 3D Secure.
     *
     * @param  int  $amount  Amount in minor units.
     * @param  array|\CashierIyzico\PaymentMethod|string|null  $card  Raw card fields, a stored card / card token, or null for the default stored card.
     *
     * @throws \CashierIyzico\Exceptions\IncompletePayment
     */
    public function charge(int $amount, PaymentMethod|array|string|null $card = null, array $options = []): Payment
    {
        return Payments::charge(
            $amount,
            $this->resolvePaymentCard($card),
            $options['buyer'] ?? $this->iyzicoBuyerPayload(),
            $options['billingAddress'] ?? $this->iyzicoBillingAddress(),
            $options,
            $this,
        );
    }

    /**
     * Start a 3D Secure charge. Return the challenge from your controller.
     *
     * Options: success_url, failure_url plus any charge option.
     */
    public function chargeWithThreeds(int $amount, PaymentMethod|array|string|null $card = null, array $options = []): ThreeDsChallenge
    {
        return Payments::chargeWithThreeds(
            $amount,
            $this->resolvePaymentCard($card),
            $options['buyer'] ?? $this->iyzicoBuyerPayload(),
            $options['billingAddress'] ?? $this->iyzicoBillingAddress(),
            $options,
            $this,
        );
    }

    /**
     * Create an iyzico hosted checkout form for a one-off charge.
     *
     * Options: success_url, failure_url, description, enabledInstallments plus any charge option.
     */
    public function checkoutCharge(int $amount, string $name, array $options = []): Checkout
    {
        return Payments::checkout(
            $amount,
            $options['buyer'] ?? $this->iyzicoBuyerPayload(),
            $options['billingAddress'] ?? $this->iyzicoBillingAddress(),
            ['description' => $name] + $options,
            $this,
        );
    }

    /**
     * Refund a payment, fully or partially (amount in minor units).
     */
    public function refund(string $paymentId, int $amount, array $options = []): array
    {
        return Payments::refund($paymentId, $amount, $options);
    }

    /**
     * Find a payment by its iyzico payment ID.
     */
    public function findPayment(string $paymentId): Payment
    {
        return Payments::find($paymentId, $this);
    }

    /**
     * Resolve the "paymentCard" object for a charge.
     */
    protected function resolvePaymentCard(PaymentMethod|array|string|null $card): array
    {
        if ($card instanceof PaymentMethod) {
            return $card->toPaymentCard();
        }

        if (is_array($card)) {
            return $card;
        }

        $token = $card ?? $this->iyzico_card_token;

        if (! $token || ! $this->iyzicoCardUserKey()) {
            throw InvalidCustomer::noCardStorage($this);
        }

        return [
            'cardUserKey' => $this->iyzicoCardUserKey(),
            'cardToken' => $token,
        ];
    }
}
