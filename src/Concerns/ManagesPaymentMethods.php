<?php

namespace CashierIyzico\Concerns;

use CashierIyzico\Cashier;
use CashierIyzico\PaymentMethod;
use Illuminate\Support\Collection;

/**
 * Stored cards via iyzico card storage (/cardstorage/*).
 *
 * iyzico has no notion of a default card, so the default is tracked locally
 * in the "iyzico_card_token", "pm_type" and "pm_last_four" columns.
 */
trait ManagesPaymentMethods
{
    /**
     * Get the iyzico card storage user key.
     */
    public function iyzicoCardUserKey(): ?string
    {
        return $this->iyzico_card_user_key;
    }

    /**
     * Store a new card with iyzico and return it.
     *
     * Note: this sends raw card data from your server and therefore puts you in PCI scope.
     *
     * @param  array{cardHolderName: string, cardNumber: string, expireMonth: string, expireYear: string, cardAlias?: string}  $card
     */
    public function addPaymentMethod(array $card, bool $makeDefault = true): PaymentMethod
    {
        $payload = [
            'conversationId' => Cashier::conversationId(),
            'card' => $card,
        ];

        if ($this->iyzicoCardUserKey()) {
            $payload['cardUserKey'] = $this->iyzicoCardUserKey();
        } else {
            $payload['email'] = $this->iyzicoEmail();
            $payload['externalId'] = (string) $this->getKey();
        }

        $response = Cashier::iyzico()->post('/cardstorage/card', $payload);

        if (! $this->iyzicoCardUserKey() && isset($response['cardUserKey'])) {
            $this->forceFill(['iyzico_card_user_key' => $response['cardUserKey']])->save();
        }

        $paymentMethod = new PaymentMethod($this, $response);

        if ($makeDefault || ! $this->hasDefaultPaymentMethod()) {
            $this->updateDefaultPaymentMethod($paymentMethod);
        }

        return $paymentMethod;
    }

    /**
     * Get the cards stored with iyzico.
     *
     * @return \Illuminate\Support\Collection<int, \CashierIyzico\PaymentMethod>
     */
    public function paymentMethods(): Collection
    {
        if (! $this->iyzicoCardUserKey()) {
            return new Collection;
        }

        $response = Cashier::iyzico()->post('/cardstorage/cards', [
            'conversationId' => Cashier::conversationId(),
            'cardUserKey' => $this->iyzicoCardUserKey(),
        ]);

        return Collection::make($response['cardDetails'] ?? [])->map(
            fn ($card) => new PaymentMethod($this, $card + ['cardUserKey' => $this->iyzicoCardUserKey()])
        );
    }

    /**
     * Determine if the billable has any stored cards.
     */
    public function hasPaymentMethod(): bool
    {
        return $this->paymentMethods()->isNotEmpty();
    }

    /**
     * Find a stored card by its token.
     */
    public function findPaymentMethod(string $cardToken): ?PaymentMethod
    {
        return $this->paymentMethods()->first(fn (PaymentMethod $card) => $card->token() === $cardToken);
    }

    /**
     * Delete a stored card.
     */
    public function deletePaymentMethod(PaymentMethod|string $cardToken): void
    {
        $cardToken = $cardToken instanceof PaymentMethod ? $cardToken->token() : $cardToken;

        Cashier::iyzico()->delete('/cardstorage/card', [
            'conversationId' => Cashier::conversationId(),
            'cardUserKey' => $this->iyzicoCardUserKey(),
            'cardToken' => $cardToken,
        ]);

        if ($this->iyzico_card_token === $cardToken) {
            $this->forceFill([
                'iyzico_card_token' => null,
                'pm_type' => null,
                'pm_last_four' => null,
            ])->save();
        }
    }

    /**
     * Delete all stored cards.
     */
    public function deletePaymentMethods(): void
    {
        $this->paymentMethods()->each(fn (PaymentMethod $card) => $this->deletePaymentMethod($card));
    }

    /**
     * Determine if the billable has a default stored card.
     */
    public function hasDefaultPaymentMethod(): bool
    {
        return (bool) $this->iyzico_card_token;
    }

    /**
     * Get the default stored card.
     */
    public function defaultPaymentMethod(): ?PaymentMethod
    {
        if (! $this->hasDefaultPaymentMethod()) {
            return null;
        }

        return $this->findPaymentMethod($this->iyzico_card_token);
    }

    /**
     * Mark a stored card as the default one used by charge().
     */
    public function updateDefaultPaymentMethod(PaymentMethod|string $paymentMethod): static
    {
        if (is_string($paymentMethod)) {
            $paymentMethod = $this->findPaymentMethod($paymentMethod)
                ?? new PaymentMethod($this, ['cardToken' => $paymentMethod]);
        }

        $this->forceFill([
            'iyzico_card_token' => $paymentMethod->token(),
            'pm_type' => $paymentMethod->association() ?? $this->pm_type,
            'pm_last_four' => $paymentMethod->lastFour() ?? $this->pm_last_four,
        ])->save();

        return $this;
    }
}
