<?php

namespace CashierIyzico;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Jsonable;
use JsonSerializable;

/**
 * A card stored with iyzico card storage (cardUserKey + cardToken).
 */
class PaymentMethod implements Arrayable, Jsonable, JsonSerializable
{
    public function __construct(protected $owner, protected array $card)
    {
    }

    public function token(): string
    {
        return $this->card['cardToken'];
    }

    public function cardUserKey(): ?string
    {
        return $this->card['cardUserKey'] ?? $this->owner?->iyzicoCardUserKey();
    }

    public function alias(): ?string
    {
        return $this->card['cardAlias'] ?? null;
    }

    public function lastFour(): ?string
    {
        return $this->card['lastFourDigits'] ?? null;
    }

    public function binNumber(): ?string
    {
        return $this->card['binNumber'] ?? null;
    }

    /**
     * The card association: VISA, MASTER_CARD, AMERICAN_EXPRESS, TROY.
     */
    public function association(): ?string
    {
        return $this->card['cardAssociation'] ?? null;
    }

    /**
     * The card type: CREDIT_CARD, DEBIT_CARD, PREPAID_CARD.
     */
    public function type(): ?string
    {
        return $this->card['cardType'] ?? null;
    }

    public function family(): ?string
    {
        return $this->card['cardFamily'] ?? null;
    }

    public function bankName(): ?string
    {
        return $this->card['cardBankName'] ?? null;
    }

    /**
     * Delete the card from iyzico card storage.
     */
    public function delete(): void
    {
        $this->owner->deletePaymentMethod($this->token());
    }

    public function owner()
    {
        return $this->owner;
    }

    /**
     * The "paymentCard" object for paying with this stored card.
     */
    public function toPaymentCard(): array
    {
        return [
            'cardUserKey' => $this->cardUserKey(),
            'cardToken' => $this->token(),
        ];
    }

    public function asIyzicoCard(): array
    {
        return $this->card;
    }

    public function toArray(): array
    {
        return $this->card;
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
        return $this->card[$key] ?? null;
    }
}
