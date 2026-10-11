<?php

namespace CashierIyzico\Api\Requests;

use CashierCore\Gateway\Data\Address;
use CashierCore\Gateway\Data\CustomerProfile;
use CashierCore\Gateway\Data\LineItem;
use CashierCore\Gateway\Data\Money;
use CashierIyzico\IyzicoConfig;
use Illuminate\Support\Str;

/**
 * Builds iyzico request bodies (buyer, addresses, basket) from cashier-core data.
 *
 * @see .reference/iyzico-docs/tr/odeme-metotlari/api/non-3ds/non-3ds-entegrasyonu/odeme-olusturma.md
 */
final class PaymentPayload
{
    public function __construct(private IyzicoConfig $config)
    {
    }

    /**
     * Common body for /payment/auth, /payment/3dsecure/initialize and the checkout form.
     *
     * @param  list<LineItem>  $items
     */
    public function make(Money $amount, CustomerProfile $customer, array $items, string $conversationId, bool $recurring, int $installments = 1): array
    {
        $billing = $this->address($customer->billingAddress, $customer->fullName());

        return [
            'conversationId' => $conversationId,
            'price' => $amount->toDecimalString(),
            'paidPrice' => $amount->toDecimalString(),
            'currency' => $amount->currency,
            'installment' => $installments,
            'basketId' => self::basketId($conversationId),
            'paymentChannel' => 'WEB',
            'paymentGroup' => $recurring ? 'SUBSCRIPTION' : 'PRODUCT',
            'buyer' => $this->buyer($customer),
            'billingAddress' => $billing,
            'shippingAddress' => $customer->shippingAddress ? $this->address($customer->shippingAddress, $customer->fullName()) : $billing,
            'basketItems' => array_map(fn (LineItem $item) => [
                'id' => Str::limit($item->id, 50, ''),
                'name' => Str::limit($item->name, 100, ''),
                'category1' => $item->category,
                'itemType' => $item->physical ? 'PHYSICAL' : 'VIRTUAL',
                'price' => $item->amount->toDecimalString(),
            ], $items),
        ];
    }

    /**
     * Deterministic basket id: 3DS completion must resend the same value as the initialization.
     */
    public static function basketId(string $conversationId): string
    {
        return 'B'.substr(hash('sha256', $conversationId), 0, 20);
    }

    public function buyer(CustomerProfile $customer): array
    {
        $address = $customer->billingAddress;

        return array_filter([
            'id' => Str::limit($customer->billableKey, 50, ''),
            'name' => $customer->firstName,
            'surname' => $customer->lastName,
            'identityNumber' => $customer->identityNumber ?: $this->config->defaultIdentityNumber,
            'email' => $customer->email,
            'gsmNumber' => $customer->phone,
            'registrationAddress' => $address->line1,
            'city' => $address->city,
            'country' => $address->country,
            'zipCode' => $address->zipCode,
            'ip' => $customer->ip,
            'registrationDate' => $customer->registeredAt?->format('Y-m-d H:i:s'),
        ], fn ($value) => $value !== null && $value !== '');
    }

    public function address(Address $address, string $fallbackName): array
    {
        return array_filter([
            'contactName' => $address->contactName ?: $fallbackName,
            'address' => trim($address->line1.' '.($address->line2 ?? '')),
            'city' => $address->city,
            'country' => $address->country,
            'zipCode' => $address->zipCode,
        ], fn ($value) => $value !== null && $value !== '');
    }
}
