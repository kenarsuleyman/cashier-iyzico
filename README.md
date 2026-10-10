# Cashier iyzico

Laravel Cashier-style subscription billing and payments for [iyzico](https://www.iyzico.com) (iyzipay).

The API follows [Laravel Cashier (Stripe)](https://laravel.com/docs/billing) where iyzico allows it. See [docs/feature-matrix.md](docs/feature-matrix.md) for what is supported, emulated or impossible on iyzico.

- Requires PHP 8.3+ and Laravel 12 or 13.
- Talks to the iyzico REST API directly (IYZWSv2 auth) using Laravel's HTTP client. It does not depend on `iyzico/iyzipay-php`.
- All amounts passed to Cashier are integers in **minor units** (kuruş / cents), as in Laravel Cashier.

## Installation

```bash
composer require cashier-iyzico/cashier-iyzico
php artisan vendor:publish --tag=cashier-migrations
php artisan migrate
```

```dotenv
IYZICO_API_KEY=sandbox-...
IYZICO_SECRET_KEY=sandbox-...
IYZICO_BASE_URL=https://sandbox-api.iyzipay.com   # https://api.iyzipay.com in production
IYZICO_MERCHANT_ID=1234567                         # only needed to verify subscription webhooks
```

Publish the config with `php artisan vendor:publish --tag=cashier-config` to change the defaults: currency (`TRY`), locale, route path (`iyzico`), cancellation buffer and so on.

### Billable model

```php
use CashierIyzico\Billable;

class User extends Authenticatable
{
    use Billable;

    // iyzico requires a full billing address for customers and buyers.
    public function iyzicoBillingAddress(): ?array
    {
        return [
            'contactName' => $this->name,
            'address' => $this->address,
            'city' => $this->city,
            'country' => 'Turkey',
            'zipCode' => $this->zip_code,
        ];
    }
}
```

By default these values are read from your model. Override any method to map your own columns:

| Method | Default |
|---|---|
| `iyzicoName()` / `iyzicoSurname()` | `first_name` / `last_name`, or `name` split on its last space |
| `iyzicoEmail()` | `email` |
| `iyzicoGsmNumber()` | `phone`. It must be a `+90...` number for Turkish customers. |
| `iyzicoIdentityNumber()` | `identity_number`, falling back to `cashier.default_identity_number` |
| `iyzicoShippingAddress()` | the billing address |

If your billable model is not `App\Models\User`, register it with `Cashier::useCustomerModel(Team::class)`.

### Scheduler

iyzico cannot cancel a subscription "at period end". It also only sends webhooks for successful and failed recurring payments. Schedule the sync command so that grace-period cancellations reach iyzico in time and subscription statuses stay up to date:

```php
// routes/console.php
Schedule::command('cashier:sync')->hourly();
```

### Webhooks

> **Using webhooks requires iyzico to enable webhook signatures (X-IYZ-SIGNATURE-V3) on your account.**
> They are not enabled by default, in the sandbox or in production. To enable them, email **entegrasyon@iyzico.com** with your merchant ID and ask for the *X-IYZ-SIGNATURE-V3 webhook signature*. Do this separately for your sandbox and live accounts.
>
> Until it is enabled, iyzico sends an empty `X-Iyz-Signature` header and no V3 header. Cashier rejects those webhooks with `403`, and iyzico retries them 3 times at 15-minute intervals before giving up. Cashier only verifies V3; the deprecated V1 and V2 signatures are not supported.

1. Ask iyzico to enable the **X-IYZ-SIGNATURE-V3** header for your account, as described above. Set `IYZICO_MERCHANT_ID`, which is required to verify subscription webhooks.
2. Set the webhook URL `https://your-app.com/iyzico/webhook` in the iyzico merchant panel, under **Ayarlar > Firma Ayarları > İşyeri Bildirimleri**. Set it in both the payment and the subscription notification fields.
3. For local testing only, `IYZICO_WEBHOOK_VERIFY=false` accepts unsigned webhooks. Never use it in production: anyone could then post fake payment and subscription events to your app.

Webhooks are optional. Without them Cashier still works. Payments complete through the 3DS and checkout callbacks, and the scheduled `cashier:sync` command picks up subscription renewals and failed payments by polling iyzico. That means up to an hour's delay, and no `SubscriptionRenewed` or `SubscriptionPaymentFailed` events.

Cashier's routes are registered without the `web` middleware group, so they need no CSRF exclusion.

## Subscriptions

First create products and pricing plans in the iyzico panel or through the API. Then list their reference codes:

```bash
php artisan cashier:plans
```

### Creating subscriptions

```php
// Hosted iyzico checkout form (recommended: card data never touches your server).
return $user->newSubscription('default', $planReferenceCode)->checkout([
    'success_url' => route('billing'),
    'failure_url' => route('billing.failed'),
]);

// Directly with card details (NON3D; puts you in PCI scope).
$user->newSubscription('default', $planReferenceCode)->create([
    'cardHolderName' => 'Ahmet Yılmaz',
    'cardNumber' => '5528790000000008',
    'expireMonth' => '12',
    'expireYear' => '2030',
    'cvc' => '123',
]);

// An additional subscription for a customer who already has an active one (no card needed).
$user->newSubscription('addon', $otherPlan)->add();

// Validate the card but don't charge anything until activated.
$subscription = $user->newSubscription('default', $plan)->pending()->create($card);
$subscription->activate();
```

All iyzico subscription charges are NON3D and use credit cards only. Trials are defined on the pricing plan (`trialPeriodDays`). During a trial, iyzico only validates the card with a 1 TL charge that it refunds immediately.

### Checking status

```php
$user->subscribed();                         // valid subscription of type "default"
$user->subscribed('default', $plan);
$user->subscribedToPlan([$monthly, $yearly]);
$user->onTrial();                            // generic (trial_ends_at on the user) or plan trial
$user->hasIncompletePayment();               // the latest recurring payment failed

$subscription = $user->subscription();
$subscription->active();
$subscription->onTrial();
$subscription->onGracePeriod();
$subscription->pending();
$subscription->unpaid();                     // alias: pastDue()
$subscription->ended();
```

`UNPAID` and `PENDING` subscriptions count as inactive. You can change that with `Cashier::keepUnpaidSubscriptionsActive()` and `Cashier::keepPendingSubscriptionsActive()`.

### Changing plans

```php
$subscription->swap($newPlan);               // upgradePeriod NOW
$subscription->swapNextPeriod($newPlan);     // upgradePeriod NEXT_PERIOD
$subscription->swap($newPlan, 'NOW', useTrial: true, resetRecurrenceCount: true);
```

iyzico has two restrictions on plan changes:

- **Same product and interval only.** The new plan must belong to the same product and have the same payment interval.
- **New reference code.** iyzico creates a new subscription reference code for the changed plan. Cashier stores it on the model for you.

There is no proration.

### Cancelling and resuming

```php
$subscription->cancel();      // stays active until the end of the period (grace period)
$subscription->resume();      // only possible while on the grace period
$subscription->cancelNow();   // cancels at iyzico immediately
```

`cancel()` only marks the subscription locally. `cashier:sync` cancels it at iyzico `cancel_buffer_hours` (24 by default) before the next charge. From then on it can no longer be resumed.

### Failed payments and card updates

```php
$subscription->retryPayment();              // retries the latest FAILED order (allowed for up to 160 days)

return $subscription->updateCard([          // iyzico hosted card update form
    'success_url' => route('billing'),
]);
return $user->updateSubscriptionCard();     // update the card for all of the customer's subscriptions
```

## Single charges

```php
// Without 3DS, with a stored card (default card or card token) or raw card fields.
$payment = $user->charge(10050, $cardTokenOrArray, ['description' => 'Pro upgrade']);
$payment->id();
$payment->isSucceeded();

// With 3D Secure: return the challenge to send the customer to their bank.
return $user->chargeWithThreeds(10050, $card, [
    'success_url' => route('checkout.done'),
    'failure_url' => route('checkout'),
]);

// iyzico hosted checkout form (installments, stored cards and iyzico wallet included).
return $user->checkoutCharge(10050, 'Annual report', ['success_url' => route('checkout.done')]);
$checkout->redirect();   // or redirect to iyzico's hosted payment page

// Guests: pass the buyer and billing address yourself.
return CashierIyzico\Payments::checkout(10050, $buyer, $billingAddress, $options);

// Refunds (partial allowed, within 365 days) and same-day cancellations.
$user->refund($paymentId, 2500);
$payment->refund();
$payment->cancel();
```

Charge options:

- **Amount:** `currency`, `installment`, `paidPrice` (for example to include installment commission).
- **Basket:** `basketId`, `basketItems` (each item: `id`, `name`, `price` in minor units, `itemType`, `category1`), `description`, `category`, `itemType`.
- **Request:** `conversationId`, `paymentGroup`, `paymentChannel`.
- **Customer overrides:** `buyer`, `billingAddress`, `shippingAddress`.

Declined charges throw `CashierIyzico\Exceptions\IncompletePayment`, which carries iyzico's `errorCode` and `errorGroup`. By default, response signatures from payment, checkout form and refund endpoints are verified.

### Installments and BIN lookup

```php
Cashier::installments(10000, '55287900');   // installment options for a price and card BIN
Cashier::binCheck('55287900');
```

## Stored cards

```php
$card = $user->addPaymentMethod([
    'cardAlias' => 'Work',
    'cardHolderName' => 'Ahmet Yılmaz',
    'cardNumber' => '5528790000000008',
    'expireMonth' => '12',
    'expireYear' => '2030',
]);

$user->paymentMethods();
$user->defaultPaymentMethod();
$user->updateDefaultPaymentMethod($cardToken);
$user->deletePaymentMethod($cardToken);
```

## Events

| Event | When |
|---|---|
| `WebhookReceived` / `WebhookHandled` | Every webhook / every webhook a handler processed |
| `SubscriptionCreated` | A subscription was stored locally |
| `SubscriptionRenewed` | `subscription.order.success` was received |
| `SubscriptionPaymentFailed` | `subscription.order.failure` was received |
| `SubscriptionCardUpdated` | The card update form was completed |
| `PaymentSucceeded` / `PaymentFailed` | A 3DS or checkout form payment finished in the callback |

To handle more webhook events, extend `CashierIyzico\Http\Controllers\WebhookController`. Handler names are built from `iyziEventType`: for example `subscription.order.success` becomes `handleSubscriptionOrderSuccess` and `CHECKOUT_FORM_AUTH` becomes `handleCheckoutFormAuth`.

## Testing

```bash
composer install
vendor/bin/phpunit
```

The test suite fakes the iyzico API with `Http::fake()`, so it needs no credentials.

### Live sandbox tests

The tests in `tests/Live` call the real iyzico sandbox. They are excluded from the default run and are skipped when no credentials are set. They refuse to run with keys that do not start with `sandbox-`.

```bash
IYZICO_SANDBOX_API_KEY=sandbox-... \
IYZICO_SANDBOX_SECRET_KEY=sandbox-... \
vendor/bin/phpunit --group live
```

You can also put the variables in a local `phpunit.xml`, a copy of `phpunit.xml.dist` that git ignores.

What the live tests cover:

- **Payments:** BIN and installment lookups, charges with real response signature checks, refunds and cancels, declined cards, 3DS and checkout form initialization, stored cards.
- **Subscriptions:** each test creates its own product and plans and deletes them afterwards. The tests cover the full lifecycle (create, sync, plan change, deferred cancel through `cashier:sync`), plan trials, pending start plus activation, `cancelNow`, and checkout form initialization.

The subscription tests need iyzico's subscription add-on enabled for the sandbox account; to get it, email entegrasyon@iyzico.com. Without it they are skipped.

Webhooks and the 3DS and checkout callbacks are not covered: they need a public URL and a browser.
