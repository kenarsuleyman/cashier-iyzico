<?php

namespace CashierIyzico\Concerns;

use CashierIyzico\Cashier;
use CashierIyzico\Exceptions\InvalidCustomer;
use Illuminate\Support\Str;

/**
 * iyzico has no "create customer" endpoint: subscription customers are created
 * implicitly when the first subscription starts (keyed on email). The customer
 * reference code is stored in the "iyzico_id" column once known.
 *
 * Override the iyzico*() methods to map your model's attributes.
 */
trait ManagesCustomer
{
    /**
     * Retrieve the iyzico subscription customer reference code.
     */
    public function iyzicoId(): ?string
    {
        return $this->iyzico_id;
    }

    /**
     * Determine if the billable has an iyzico subscription customer reference code.
     */
    public function hasIyzicoId(): bool
    {
        return ! is_null($this->iyzico_id);
    }

    /**
     * Retrieve the iyzico subscription customer.
     *
     * @throws \CashierIyzico\Exceptions\InvalidCustomer
     */
    public function asIyzicoCustomer(): array
    {
        $this->assertCustomerExists();

        return Cashier::iyzico()->get("/v2/subscription/customers/{$this->iyzicoId()}")['data'] ?? [];
    }

    /**
     * Update the iyzico subscription customer with the given details.
     */
    public function updateIyzicoCustomer(array $details = []): array
    {
        $this->assertCustomerExists();

        return Cashier::iyzico()->post(
            "/v2/subscription/customers/{$this->iyzicoId()}",
            $details
        )['data'] ?? [];
    }

    /**
     * Push the billable's current details to the iyzico subscription customer.
     */
    public function syncIyzicoCustomerDetails(): array
    {
        $customer = $this->iyzicoCustomerPayload();

        return $this->updateIyzicoCustomer($customer);
    }

    /**
     * The "customer" object used to start subscriptions.
     *
     * @return array{name: string, surname: string, email: string, gsmNumber: string, identityNumber: string, billingAddress: array, shippingAddress?: array}
     */
    public function iyzicoCustomerPayload(): array
    {
        return array_filter([
            'name' => $this->iyzicoName(),
            'surname' => $this->iyzicoSurname(),
            'email' => $this->iyzicoEmail(),
            'gsmNumber' => $this->iyzicoGsmNumber(),
            'identityNumber' => $this->iyzicoIdentityNumber(),
            'billingAddress' => $this->iyzicoBillingAddress(),
            'shippingAddress' => $this->iyzicoShippingAddress(),
        ], fn ($value) => ! is_null($value));
    }

    /**
     * The "buyer" object used for one-off payments.
     */
    public function iyzicoBuyerPayload(): array
    {
        $address = $this->iyzicoBillingAddress();

        return array_filter([
            'id' => (string) $this->getKey(),
            'name' => $this->iyzicoName(),
            'surname' => $this->iyzicoSurname(),
            'identityNumber' => $this->iyzicoIdentityNumber(),
            'email' => $this->iyzicoEmail(),
            'gsmNumber' => $this->iyzicoGsmNumber(),
            'registrationAddress' => $address['address'] ?? null,
            'city' => $address['city'] ?? null,
            'country' => $address['country'] ?? null,
            'zipCode' => $address['zipCode'] ?? null,
            'registrationDate' => $this->created_at?->format('Y-m-d H:i:s'),
            'ip' => request()?->ip(),
        ], fn ($value) => ! is_null($value));
    }

    /**
     * Get the first name used for iyzico.
     */
    public function iyzicoName(): ?string
    {
        if (isset($this->first_name)) {
            return $this->first_name;
        }

        $name = trim((string) ($this->name ?? ''));

        return Str::contains($name, ' ') ? Str::beforeLast($name, ' ') : ($name ?: null);
    }

    /**
     * Get the surname used for iyzico.
     */
    public function iyzicoSurname(): ?string
    {
        if (isset($this->last_name)) {
            return $this->last_name;
        }

        $name = trim((string) ($this->name ?? ''));

        return Str::contains($name, ' ') ? Str::afterLast($name, ' ') : ($name ?: null);
    }

    public function iyzicoEmail(): ?string
    {
        return $this->email ?? null;
    }

    /**
     * Get the GSM number used for iyzico (e.g. "+905350000000").
     */
    public function iyzicoGsmNumber(): ?string
    {
        return $this->phone ?? null;
    }

    /**
     * Get the identity number (TCKN) used for iyzico.
     */
    public function iyzicoIdentityNumber(): ?string
    {
        return $this->identity_number ?? config('cashier.default_identity_number');
    }

    /**
     * Get the billing address used for iyzico.
     *
     * @return array{address: string, city: string, country: string, contactName: string, zipCode?: string}|null
     */
    public function iyzicoBillingAddress(): ?array
    {
        return null;
    }

    /**
     * Get the shipping address used for iyzico. Defaults to the billing address.
     */
    public function iyzicoShippingAddress(): ?array
    {
        return $this->iyzicoBillingAddress();
    }

    /**
     * @throws \CashierIyzico\Exceptions\InvalidCustomer
     */
    protected function assertCustomerExists(): void
    {
        if (! $this->hasIyzicoId()) {
            throw InvalidCustomer::notYetCreated($this);
        }
    }

    /**
     * Ensure the details iyzico requires for a customer are present.
     *
     * @throws \CashierIyzico\Exceptions\InvalidCustomer
     */
    public function assertIyzicoCustomerDetails(array $customer): void
    {
        foreach (['name', 'surname', 'email', 'gsmNumber', 'identityNumber', 'billingAddress'] as $field) {
            if (empty($customer[$field])) {
                throw InvalidCustomer::missingDetails($this, $field);
            }
        }
    }
}
