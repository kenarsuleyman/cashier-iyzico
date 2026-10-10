<?php

namespace CashierIyzico;

use CashierIyzico\Iyzico\IyzicoClient;
use CashierIyzico\Iyzico\Signature;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Money\Currencies\ISOCurrencies;
use Money\Currency;
use Money\Formatter\IntlMoneyFormatter;
use Money\Money;
use NumberFormatter;

class Cashier
{
    const VERSION = '0.1.0';

    /**
     * The custom currency formatter.
     *
     * @var callable|null
     */
    protected static $formatCurrencyUsing;

    /**
     * Indicates if Cashier routes will be registered.
     */
    public static bool $registersRoutes = true;

    /**
     * Indicates if Cashier will mark UNPAID subscriptions as inactive.
     */
    public static bool $deactivateUnpaid = true;

    /**
     * Indicates if Cashier will mark PENDING subscriptions as inactive.
     */
    public static bool $deactivatePending = true;

    public static string $customerModel = 'App\\Models\\User';

    public static string $subscriptionModel = Subscription::class;

    /**
     * Get the billable entity instance by iyzico subscription customer reference code.
     */
    public static function findBillable(?string $iyzicoId)
    {
        if (! $iyzicoId) {
            return null;
        }

        $model = static::$customerModel;

        $builder = in_array(SoftDeletes::class, class_uses_recursive($model))
            ? $model::withTrashed()
            : new $model;

        return $builder->where('iyzico_id', $iyzicoId)->first();
    }

    /**
     * Get the iyzico API client.
     */
    public static function iyzico(): IyzicoClient
    {
        return app(IyzicoClient::class);
    }

    /**
     * Get the signature helper.
     */
    public static function signature(): Signature
    {
        return app(Signature::class);
    }

    /**
     * Retrieve installment options for a price, optionally narrowed to a card BIN.
     *
     * @return array The "installmentDetails" list from iyzico.
     */
    public static function installments(int $amount, ?string $binNumber = null, array $options = []): array
    {
        $response = static::iyzico()->post('/payment/iyzipos/installment', array_filter([
            'conversationId' => $options['conversationId'] ?? static::conversationId(),
            'price' => static::toDecimal($amount),
            'binNumber' => $binNumber,
        ], fn ($value) => $value !== null));

        return $response['installmentDetails'] ?? [];
    }

    /**
     * Look up card details (bank, type, association) by its first 6-8 digits.
     */
    public static function binCheck(string $binNumber): array
    {
        return static::iyzico()->post('/payment/bin/check', [
            'conversationId' => static::conversationId(),
            'binNumber' => $binNumber,
        ]);
    }

    /**
     * Set the custom currency formatter.
     */
    public static function formatCurrencyUsing(callable $callback): void
    {
        static::$formatCurrencyUsing = $callback;
    }

    /**
     * Format the given amount (in minor units) into a displayable currency.
     */
    public static function formatAmount(int $amount, ?string $currency = null, ?string $locale = null, array $options = []): string
    {
        if (static::$formatCurrencyUsing) {
            return call_user_func(static::$formatCurrencyUsing, $amount, $currency, $locale, $options);
        }

        $money = new Money($amount, new Currency(strtoupper($currency ?? config('cashier.currency'))));

        $locale = $locale ?? config('cashier.currency_locale');

        $numberFormatter = new NumberFormatter($locale, NumberFormatter::CURRENCY);

        if (isset($options['min_fraction_digits'])) {
            $numberFormatter->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, $options['min_fraction_digits']);
        }

        $moneyFormatter = new IntlMoneyFormatter($numberFormatter, new ISOCurrencies());

        return $moneyFormatter->format($money);
    }

    /**
     * Convert an amount in minor units to the decimal string iyzico expects: 1050 => "10.5".
     */
    public static function toDecimal(int $amount): string
    {
        $sign = $amount < 0 ? '-' : '';
        $amount = abs($amount);

        return Signature::stripTrailingZeros(sprintf('%s%d.%02d', $sign, intdiv($amount, 100), $amount % 100));
    }

    /**
     * Convert a decimal amount returned by iyzico to minor units: "10.5" => 1050.
     */
    public static function toMinorUnits(string|int|float|null $amount): int
    {
        if ($amount === null || $amount === '') {
            return 0;
        }

        $amount = is_float($amount) ? sprintf('%.8F', $amount) : (string) $amount;

        $negative = str_starts_with($amount, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($amount, '-')), 2, '0');

        $fraction = str_pad(substr($fraction, 0, 3), 3, '0');
        $minor = (int) $whole * 100 + (int) round(((int) $fraction) / 10);

        return $negative ? -$minor : $minor;
    }

    /**
     * Convert an iyzico timestamp (epoch milliseconds or seconds) to a Carbon instance.
     */
    public static function toCarbon(int|string|null $timestamp): ?Carbon
    {
        if ($timestamp === null || $timestamp === '' || (int) $timestamp === 0) {
            return null;
        }

        $timestamp = (int) $timestamp;

        // iyzico mostly returns epoch milliseconds, but some docs call them "unix timestamps".
        return $timestamp > 99999999999
            ? Carbon::createFromTimestampMs($timestamp)
            : Carbon::createFromTimestamp($timestamp);
    }

    /**
     * Generate a new conversation ID used to match requests and responses.
     */
    public static function conversationId(): string
    {
        return (string) Str::uuid();
    }

    /**
     * Configure Cashier to not register its routes.
     */
    public static function ignoreRoutes(): static
    {
        static::$registersRoutes = false;

        return new static;
    }

    /**
     * Configure Cashier to keep UNPAID subscriptions active.
     */
    public static function keepUnpaidSubscriptionsActive(): static
    {
        static::$deactivateUnpaid = false;

        return new static;
    }

    /**
     * Configure Cashier to keep PENDING subscriptions active.
     */
    public static function keepPendingSubscriptionsActive(): static
    {
        static::$deactivatePending = false;

        return new static;
    }

    public static function useCustomerModel(string $customerModel): void
    {
        static::$customerModel = $customerModel;
    }

    public static function useSubscriptionModel(string $subscriptionModel): void
    {
        static::$subscriptionModel = $subscriptionModel;
    }
}
