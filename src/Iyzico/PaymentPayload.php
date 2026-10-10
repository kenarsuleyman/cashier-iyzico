<?php

namespace CashierIyzico\Iyzico;

use CashierIyzico\Cashier;
use InvalidArgumentException;

/**
 * Builds the common request body for /payment/auth, /payment/3dsecure/initialize
 * and the checkout form initialize endpoint.
 *
 * Amounts are given in minor units and converted to iyzico decimals.
 */
class PaymentPayload
{
    /**
     * @param  int  $amount  Basket total in minor units ("price").
     * @param  array  $buyer  iyzico "buyer" object.
     * @param  array|null  $billingAddress  iyzico "billingAddress" object.
     * @param  array  $options  conversationId, currency, installment, paidPrice, basketId, paymentGroup,
     *                          paymentChannel, description, category, itemType, basketItems, shippingAddress
     */
    public static function make(int $amount, array $buyer, ?array $billingAddress, array $options = []): array
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('The charge amount must be greater than zero.');
        }

        if (empty($billingAddress)) {
            throw new InvalidArgumentException('iyzico requires a billing address for payments.');
        }

        $basketItems = static::basketItems($amount, $options);

        $payload = [
            'conversationId' => $options['conversationId'] ?? Cashier::conversationId(),
            'price' => Cashier::toDecimal($amount),
            'paidPrice' => Cashier::toDecimal($options['paidPrice'] ?? $amount),
            'currency' => strtoupper($options['currency'] ?? config('cashier.currency')),
            'installment' => (int) ($options['installment'] ?? 1),
            'basketId' => (string) ($options['basketId'] ?? 'B'.substr(md5(uniqid('', true)), 0, 12)),
            'paymentChannel' => $options['paymentChannel'] ?? 'WEB',
            'paymentGroup' => $options['paymentGroup'] ?? 'PRODUCT',
            'buyer' => $buyer,
            'billingAddress' => $billingAddress,
            'shippingAddress' => $options['shippingAddress'] ?? $billingAddress,
            'basketItems' => $basketItems,
        ];

        foreach (['callbackUrl', 'enabledInstallments', 'paymentSource'] as $key) {
            if (isset($options[$key])) {
                $payload[$key] = $options[$key];
            }
        }

        return $payload;
    }

    /**
     * Build the basket. iyzico requires the item prices to add up to "price".
     */
    protected static function basketItems(int $amount, array $options): array
    {
        if (! empty($options['basketItems'])) {
            $total = 0;

            $items = array_map(function (array $item) use (&$total) {
                $total += (int) $item['price'];

                return array_filter([
                    'id' => (string) $item['id'],
                    'name' => $item['name'],
                    'category1' => $item['category1'] ?? $item['category'] ?? 'General',
                    'category2' => $item['category2'] ?? null,
                    'itemType' => $item['itemType'] ?? 'VIRTUAL',
                    'price' => Cashier::toDecimal((int) $item['price']),
                    'subMerchantKey' => $item['subMerchantKey'] ?? null,
                    'subMerchantPrice' => isset($item['subMerchantPrice']) ? Cashier::toDecimal((int) $item['subMerchantPrice']) : null,
                ], fn ($value) => ! is_null($value));
            }, $options['basketItems']);

            if ($total !== $amount) {
                throw new InvalidArgumentException("The basket item prices ({$total}) must add up to the charge amount ({$amount}).");
            }

            return $items;
        }

        return [[
            'id' => (string) ($options['itemId'] ?? 'ITEM-1'),
            'name' => $options['description'] ?? config('app.name', 'Payment'),
            'category1' => $options['category'] ?? 'General',
            'itemType' => $options['itemType'] ?? 'VIRTUAL',
            'price' => Cashier::toDecimal($amount),
        ]];
    }
}
