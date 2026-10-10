# Cashier iyzico

[iyzico](https://www.iyzico.com) (iyzipay) gateway driver for **cashier-core**, a Laravel Cashier-style subscription billing engine.

- **Subscriptions** (trials, proration, quantities, coupons, dunning, receipts…) are run by cashier-core's own engine. This package does **not** use iyzico's subscription API.
- **This package** stores cards with iyzico card storage, charges them without 3DS for renewals (`paymentGroup=SUBSCRIPTION`), and runs 3DS and checkout-form payments. It also handles refunds, lookups and webhooks.
- **It talks to the iyzico REST API directly** (IYZWSv2) through Laravel's HTTP client, with response, callback and webhook signature verification.

Requires PHP 8.3+ and Laravel 12 or 13.

## Installation

```bash
composer require cashier-core/cashier-core cashier-iyzico/cashier-iyzico
php artisan vendor:publish --tag=cashier-migrations
php artisan migrate
```

```dotenv
CASHIER_GATEWAY=iyzico
IYZICO_API_KEY=sandbox-...
IYZICO_SECRET_KEY=sandbox-...
IYZICO_BASE_URL=https://sandbox-api.iyzipay.com   # https://api.iyzipay.com in production
IYZICO_MERCHANT_ID=1234567                         # needed to verify webhooks
```

Then follow the cashier-core README: add the `Billable` trait, define prices in `config/cashier-prices.php`, and schedule `cashier:bill`.

## Requirements on your iyzico account

- **NON3D payments must be allowed.** Renewals charge the saved card without 3D Secure. If iyzico forces 3DS on your account, or for a debit card (error 10217), the renewal fails. The engine then sends `PaymentActionRequired` with a link to the pay page, where the customer completes 3DS.
- **Card storage** (Kart Saklama) must be enabled.
- **Webhooks are optional.** The engine works without them, because callbacks and the billing run finalize payments. To use them, set `https://your-app.com/cashier/webhook/iyzico` in the merchant panel and ask entegrasyon@iyzico.com to enable **X-IYZ-SIGNATURE-V3**. Until it is enabled, webhooks are rejected with 403.

## How payments map to iyzico

| cashier-core | iyzico |
|---|---|
| Idempotency key of each attempt | `conversationId`; `basketId` is derived from it |
| Off-session charge (renewals, `charge()`) | `POST /payment/auth` with `cardUserKey` + `cardToken` |
| On-session payment with a card (`pay(['card' => …])`, `checkout(['card' => …])`) | 3DS: when the card is to be saved, it is first stored with `/cardstorage/card` and 3DS runs with the token; then `/payment/3dsecure/initialize`, the callback, and `/payment/v2/3dsecure/auth` |
| On-session payment without a card | Checkout form (redirect to `paymentPageUrl`); the result is fetched by token |
| Pay page with a saved card | 3DS with `cardUserKey` + `cardToken` |
| Reconciliation of unknown outcomes | `/payment/detail` by `paymentConversationId` (`5087` = not found) |
| Refunds | `/v2/payment/refund` (amount based, partial allowed) |
| Saved cards | `/cardstorage/card(s)`; the customer reference is `cardUserKey` |

⚠️ **iyzico does not reject a reused `conversationId`: it charges again.** cashier-core never re-sends a charge whose outcome is unknown. It looks the charge up first and retries with a new key.

**Saving a card through 3DS.** iyzico's `registerCard=1` on 3DS does not return the token, and it does not attach the card to the customer's `cardUserKey` either. So when a 3DS payment should save the card, the driver stores it first through card storage and pays with the token. If 3DS then fails, the stored card is deleted again.

**Saving a card through the hosted checkout form.** The form only stores a new card when the customer ticks "save card". If the customer pays with a card they had already stored, the driver links that card (matched on BIN and last four digits). For subscriptions, prefer 3DS with your own card form, which always saves the card. Alternatively, the engine's dunning and pay page cover the case where no card was saved.

**Declines.** They map to cashier-core decline types:
- **Hard** (`10012`, `10034`, `10041`, `10043`, `10054`, `10057`, `10093`): not retried until the card changes.
- **Authentication** (`10217`): the customer must complete 3DS.
- **Soft** (everything else, e.g. `10051`): retried on the dunning schedule.

## Extras

```php
use CashierCore\Cashier;
use CashierCore\Gateway\Data\Money;

$gateway = Cashier::gateway('iyzico');
$gateway->installmentOptions(Money::of(10000, 'TRY'), '55287900'); // taksit
$gateway->binCheck('55287900');
```

## Testing

```bash
composer install            # links ../cashier-core through a path repository
vendor/bin/phpunit          # offline: the iyzico API is faked with Http::fake()
vendor/bin/phpunit --group live   # real sandbox; needs IYZICO_SANDBOX_API_KEY / IYZICO_SANDBOX_SECRET_KEY (e.g. in a local phpunit.xml)
```

The live suite runs these against the iyzico sandbox:
- card storage;
- charges, with real response-signature checks;
- lookup by `conversationId`;
- refunds and declines;
- 3DS and checkout-form initialization;
- a full renewal through `cashier:bill`.
