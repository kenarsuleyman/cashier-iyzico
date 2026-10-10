<?php

namespace CashierIyzico;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Jsonable;
use JsonSerializable;

/**
 * Wraps an iyzico payment response (/payment/auth, 3DS auth, checkout form result, /payment/detail).
 */
class Payment implements Arrayable, Jsonable, JsonSerializable
{
    public function __construct(protected array $payment, protected $owner = null)
    {
    }

    public function id(): ?string
    {
        return isset($this->payment['paymentId']) ? (string) $this->payment['paymentId'] : null;
    }

    public function conversationId(): ?string
    {
        return $this->payment['conversationId'] ?? null;
    }

    public function basketId(): ?string
    {
        return $this->payment['basketId'] ?? null;
    }

    public function currency(): string
    {
        return $this->payment['currency'] ?? config('cashier.currency');
    }

    /**
     * The basket total ("price") formatted for display.
     */
    public function amount(): string
    {
        return Cashier::formatAmount($this->rawAmount(), $this->currency());
    }

    /**
     * The basket total ("price") in minor units.
     */
    public function rawAmount(): int
    {
        return Cashier::toMinorUnits($this->payment['price'] ?? 0);
    }

    /**
     * The amount actually charged ("paidPrice", including installment commission) in minor units.
     */
    public function rawPaidAmount(): int
    {
        return Cashier::toMinorUnits($this->payment['paidPrice'] ?? 0);
    }

    public function installment(): int
    {
        return (int) ($this->payment['installment'] ?? 1);
    }

    /**
     * Determine if the payment succeeded and passed fraud checks.
     */
    public function isSucceeded(): bool
    {
        if (($this->payment['status'] ?? null) !== 'success') {
            return false;
        }

        if (isset($this->payment['paymentStatus']) && $this->payment['paymentStatus'] !== 'SUCCESS') {
            return false;
        }

        return $this->fraudStatus() !== -1;
    }

    /**
     * iyzico fraud status: 1 = approved, 0 = under review (do not ship yet), -1 = rejected.
     */
    public function fraudStatus(): ?int
    {
        return isset($this->payment['fraudStatus']) ? (int) $this->payment['fraudStatus'] : null;
    }

    public function isUnderFraudReview(): bool
    {
        return $this->fraudStatus() === 0;
    }

    public function cardAssociation(): ?string
    {
        return $this->payment['cardAssociation'] ?? null;
    }

    public function cardType(): ?string
    {
        return $this->payment['cardType'] ?? null;
    }

    public function lastFour(): ?string
    {
        return $this->payment['lastFourDigits'] ?? null;
    }

    /**
     * Basket item transactions. Store their "paymentTransactionId" if you need item-level refunds.
     */
    public function itemTransactions(): array
    {
        return $this->payment['itemTransactions'] ?? [];
    }

    /**
     * Refund the payment (fully, or partially when an amount in minor units is given).
     */
    public function refund(?int $amount = null, array $options = []): array
    {
        return Payments::refund($this->id(), $amount ?? $this->rawPaidAmount(), $options + ['currency' => $this->currency()]);
    }

    /**
     * Cancel (void) the payment. Only possible on the same day, for the full amount.
     */
    public function cancel(string $reason = 'OTHER', ?string $description = null): array
    {
        return Payments::cancel($this->id(), $reason, $description);
    }

    public function owner()
    {
        return $this->owner;
    }

    public function asIyzicoPayment(): array
    {
        return $this->payment;
    }

    public function toArray(): array
    {
        return $this->payment;
    }

    public function toJson($options = 0): string
    {
        return json_encode($this->jsonSerialize(), $options);
    }

    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function __get(string $key)
    {
        return $this->payment[$key] ?? null;
    }
}
