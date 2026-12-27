# Feature matrix: cashier-iyzico vs Laravel Cashier (Stripe 16.x)

**Hard limits of the iyzico Subscription API (from the docs):**
- Credit cards only, and **every charge is NON3D** (no 3DS, no debit cards).
- Plan currencies: TRY, USD, EUR.
- One plan per subscription, with no quantity and no metered billing.
- Plan price can't be edited. Upgrade only works within the same product and the same billing interval, it creates a *new* subscription reference, and the docs say nothing about proration.
- No pause or resume. No coupons, invoices or tax handling.
- Customers can't be created through the API; they are created when a subscription starts.
- Only 2 subscription webhooks exist: `subscription.order.success` and `subscription.order.failure`.
- No automatic retry schedule; failed payments are retried manually, within 160 days.

**Legend:**
- ✅ native: an iyzico API covers it directly.
- 🟡 emulated: built locally in the package on top of iyzico.
- ❌ not feasible, or out of scope for v1.

| Cashier Stripe feature | iyzico support | How |
|---|---|---|
| **Customers** | | |
| createAsCustomer / createOrGet | 🟡 | The subscription customer is created when the first subscription starts. For one-off and saved-card flows we store `cardUserKey` (card storage). We keep `iyzico_customer_reference` and `iyzico_card_user_key` on the billable model. |
| updateCustomer / syncCustomerDetails | ✅ | `POST /v2/subscription/customers/{ref}` (needs name, surname, email, gsmNumber, identityNumber, billingAddress) |
| Cashier::findBillable | ✅ | Local lookup |
| Customer balance, tax IDs | ❌ | Not offered by iyzico |
| Billing portal | 🟡 | No hosted portal. We offer `updateCardUrl()` (the hosted card-update form) plus optional Blade views. |
| **Payment methods** | | |
| Saving a card without charging (SetupIntent) | ✅ | Card storage `POST /cardstorage/card` returns `cardUserKey` + `cardToken` (needs raw card data, so PCI scope applies). Alternatively save during checkout. |
| paymentMethods / deletePaymentMethod | ✅ | `/cardstorage/cards`, `DELETE /cardstorage/card` |
| defaultPaymentMethod / updateDefault | 🟡 | Kept locally (`pm_type`, `pm_last_four`). For subscriptions, use the card-update checkout form. |
| **Subscriptions** | | |
| newSubscription()->create() | ✅ | `/v2/subscription/initialize` (NON3D card) or `initialize/with-customer` |
| newSubscription()->checkout() | ✅ | Subscription Checkout Form: initialize, then the callback route retrieves the result by token |
| Multiple subscriptions per user (`type`) | ✅ | Handled locally with the `type` column |
| Trials (with card) | ✅ | Plan `trialPeriodDays`. A 1 TL validation charge is made and refunded. |
| `trialDays()` overriding the plan's trial | ❌ | The trial is fixed on the plan; you'd need one plan per trial length |
| Generic trial (no card) | 🟡 | Purely local `trial_ends_at` |
| endTrial / extendTrial | ❌ | Not in the API |
| subscribed / onPlan / valid / active / scopes | 🟡 | Local status columns, synced from webhooks and polling |
| swap() (plan change) | ✅ (restricted) | `upgrade` with `NOW` or `NEXT_PERIOD`, same product and interval only. The subscription reference changes and we must follow it. |
| Proration (prorate / noProrate) | ❌ | Not documented |
| Quantities / multiple prices / metered usage | ❌ | One plan per subscription |
| cancel() with a grace period | 🟡 | Set `ends_at` locally to the end of the current period. A scheduled command calls iyzico `cancel` before the next charge, so `resume()` stays possible during the grace period. |
| cancelNow() | ✅ | `/subscriptions/{ref}/cancel` |
| resume() | 🟡 | Only during the local grace period, before the deferred cancel has gone through |
| Pending/inactive start, then activate | ✅ | `subscriptionInitialStatus=PENDING` plus `/activate` (no Stripe equivalent; useful extra) |
| pastDue / incomplete handling | 🟡 | `UNPAID` status from the failure webhook. `retryPayment()` calls `/operation/retry`. Optional dunning schedule via a scheduled command. |
| anchorBillingCycleOn | ❌ | Not in the API |
| Coupons / promotion codes | ❌ (🟡 later) | Not in the API. Could be faked with discounted plans. |
| **One-off charges** | | |
| charge() | ✅ | Non-3DS `/payment/auth` using card data or a stored card. Requires buyer, address and basket items, so we build these from the billable. |
| SCA / 3DS confirmation (IncompletePayment) | ✅ | `/payment/3dsecure/initialize` → bank page → callback route → `/payment/v2/3dsecure/auth`. This replaces Cashier's `cashier.payment` route. |
| checkoutCharge / guest checkout | ✅ | Checkout Form (`/checkoutform/initialize/auth/ecom`), returned as a Responsable redirect or iframe |
| Pay with iyzico | ✅ extra | PWI initialize and retrieve |
| Pre-auth + capture (`Payment::capture`) | ✅ | preauth / postauth (capture within 25 days, up to +10% of the hold) |
| refund() | ✅ | v2 amount-based `/v2/payment/refund` (partial, within 365 days: `Capabilities::$refundWindowDays`). Also `cancel` for full same-day voids. |
| findPayment | ✅ | `/payment/detail` |
| Installments (taksit) / BIN lookup | ✅ extra | `/payment/iyzipos/installment`, `/payment/bin/check` (no Stripe equivalent) |
| **Invoices** | | |
| invoices() / findInvoice / PDF download | 🟡 | Build local receipts from payments and subscription orders, rendered with dompdf. Legal e-Fatura / e-Arşiv is out of scope; we expose an interface for it. |
| upcomingInvoice / previewInvoice | 🟡 | Simple estimate: the plan price at the next period date |
| invoiceFor / tab | ❌ | Charge directly instead |
| **Taxes** | | |
| Stripe Tax / taxRates | ❌ | iyzico prices are gross amounts. We can optionally add KDV breakdown display on receipts. |
| **Webhooks** | | |
| Webhook route + controller | ✅ | `POST /iyzico/webhook`, with handlers for payment events and `subscription.order.success` / `subscription.order.failure` |
| Signature verification middleware | ✅ | Verify `X-IYZ-SIGNATURE-V3` with `hash_equals`. V3 must be enabled by emailing iyzico. |
| WebhookReceived / WebhookHandled events | ✅ | Same design as Cashier, plus domain events (SubscriptionRenewed, SubscriptionPaymentFailed) |
| `cashier:webhook` command (registers the endpoint) | ❌ | Webhook URLs are set in the merchant panel; only the `/payment/notification/update` URL can be changed through the API |
| Status sync for events iyzico doesn't send | 🟡 | A `cashier:sync` command polls `GET /v2/subscription/subscriptions/{ref}` |
| **Infrastructure** | | |
| Migrations / config / custom models / currency formatting | ✅ | Same layout as Cashier. Currency defaults to TRY with `tr` locale. iyzico amounts are decimal strings, not cents. |
| Products and plans | 🟡 extra | `cashier:plans` command or config-driven sync of products and pricing plans (Stripe users do this in the dashboard; iyzico has an API for it) |
| Response signature validation | ✅ extra | Verify the `signature` field on payment, checkout form and refund responses (the SDK doesn't do this) |
| Testing | 🟡 | Our own HTTP client on Laravel `Http`, so tests can use `Http::fake()` with fixtures. Optional sandbox integration suite. |

**Recommendation on the SDK:** don't depend on `iyzipay-php` at runtime.
- Its problems: a static global curl client with no timeouts or error handling, PHP 8.4 deprecations, no webhook or response signature checks, and open subscription bugs (#145, #194).
- The alternative: IYZWSv2 auth is about 20 lines of code, so write a thin client on Laravel's `Http` instead. Keep the SDK in `.reference/` for request shapes and samples.

**Possible v2 direction (not in this plan):** a self-managed billing engine. It would store cards with card storage and run recurring charges from the scheduler. That would make quantities, proration, coupons, multiple items and flexible trials possible. The cost is that we would own retries, the risk around non-3DS recurring charges, and the related rules.


## Checked against the local docs (2026-10-10)

1. **Cancel takes effect immediately. Verified in sandbox (2026-10-11).**
   - After `POST .../cancel`, the status is `CANCELED` and the details include a `canceledAt` timestamp.
   - The next `WAITING` order becomes `SUBSCRIPTION_CANCELED`, an order status the docs don't list.
   - This confirms the design: local grace period, with the iyzico cancel deferred until `cashier:sync`.
2. **`initialize/with-customer` needs an active subscription. Confirmed.**
   - The docs say: "Eğer kullanıcının aktif bir aboneliği bulunmuyorsa customerReferenceCode ile yeni bir abonelik başlatılmamaktadır" (if the customer has no active subscription, a new one can't be started with customerReferenceCode).
   - Consequence: after a customer's last subscription is cancelled, starting a new one needs card details again or the Checkout Form. So `resume()` after the grace period ends is not possible.
3. **The undocumented endpoints.** They appear only in `on-hazirliklar/limitler.md`.
   - `GET /v2/subscription/orders/{subscriptionOrderReferenceCode}` is listed as "İşlem Detayı Raporlama", which means the detail of one subscription order (period).
   - `retrieve-subscription-url` has no description.
   - Both can be probed in sandbox later. Neither is needed for v1.
4. **`force3ds`.**
   - From `ek-servisler/taksit-ve-bin-sorgulama.md`: if the merchant account is set to require 3DS, `force3ds` is always 1.
   - Subscription charges are always NON3D, so the merchant account must be allowed to do NON3D. Document this as a setup requirement.
   - For one-off `charge()`, check `force3ds` with a BIN lookup and switch to the 3DS flow when it is 1. Debit cards also need 3DS (error 10217).
5. **The save-card flag is `registerCard`.** That's the name in every OpenAPI schema and in the SDK's `PaymentCard`. The prose on `ek-servisler/kart-saklama.md` (`registeredCard`) is a typo.
6. **PENDING has a second meaning.** The status table says PENDING also means "abonelik durdurulmuş" (the subscription was stopped). There is still no pause endpoint, and `activate` is documented only for subscriptions *started* as PENDING.

## Implementation status (v0.1, 2026-10-11)

**Implemented**
- **API client and signatures:** IYZWSv2 client (`src/Iyzico/IyzicoClient.php`). Response, 3DS callback and webhook V3 signatures (`src/Iyzico/Signature.php`).
- **Customers:** customer sync and update via the `iyzico*()` mapping methods.
- **Stored cards:** add, list, delete. The default card is tracked locally.
- **Subscriptions:**
  - Start by card (NON3D), through the checkout form, or for an existing customer. Pending start plus `activate()`.
  - Multiple subscriptions per user, plan trials and generic trials.
  - `swap` (upgrade NOW or NEXT_PERIOD), `cancel` with a deferred iyzico cancel, `resume`, `cancelNow`.
  - `retryPayment`, the card-update form, and `syncIyzicoStatus` (follows upgrades made outside Cashier).
- **One-off payments:** `charge` (NON3D), 3DS completed through `/payment/v2/3dsecure/auth`, payment checkout form (including guests), refund v2, cancel, `findPayment`, installments, BIN lookup.
- **Webhooks:** `subscription.order.success` and `subscription.order.failure`, plus generic dispatch for payment events.
- **Commands:** `cashier:sync` (deferred cancels and polling) and `cashier:plans`.

**Not yet implemented** (possible next steps)
- Local receipts/invoices with PDF rendering.
- Product and plan management commands (create/update). Today `cashier:plans` only lists them.
- Pre-auth/capture, Pay with iyzico, and storing a card during checkout.
- Live sandbox suite: 15 tests, all passing (2026-10-11). Webhooks and the 3DS and checkout callbacks are not covered, because they need a public URL and a browser.

## Verified against the iyzico sandbox (2026-10-11)

All 15 live tests pass (`--group live`). What the sandbox showed, compared with the docs:

- **Subscription details shape (the docs are wrong here).** `GET /v2/subscription/subscriptions/{ref}` returns the subscription directly under `data`. The docs show a paginated `data.items[0]`. Search (`GET /v2/subscription/subscriptions`) does return `data.items`. Cashier accepts both.
- **Response signatures.** Our implementation matches iyzico's for `/payment/auth`, `/payment/detail`, `/v2/payment/refund`, 3DS initialize and checkout form initialize.
- **Plan upgrade.** It returns a new subscription `referenceCode`, as documented.
- **Order statuses.** Besides `WAITING`, `SUCCESS` and `FAILED`, orders can be `SUBSCRIPTION_CANCELED`.
- **Timestamps.** Subscription and order timestamps are epoch milliseconds.

## Verified end to end on the test server (2026-10-11)

Tested from a real browser against a deployed test app:

- **Hosted pages and callbacks all work.**
  - 3DS: mock bank page, then the callback. The callback carries a `signature`, which Cashier verifies; then `/payment/v2/3dsecure/auth`.
  - Payment checkout form, subscription checkout form and card update form: each callback is handled and the matching event fires.
- **Webhooks are not signed unless iyzico enables it.** Without V3 enabled, iyzico sends `X-Iyz-Signature: ""` (empty) and no V3 header, so Cashier rejects the webhooks (403). The README tells users to contact entegrasyon@iyzico.com.
- **Webhook event types seen:**
  - `API_AUTH`, for non-3DS charges, including declines with `status: FAILURE`.
  - `THREE_DS_CALLBACK` and `THREE_DS_AUTH`.
  - `CHECKOUT_FORM_AUTH`, for payment and subscription checkout forms and for the card-update validation charge.
  - `subscription.order.success`, which is also sent for the **first** charge of a subscription, not only renewals.
- **Upgrade with NOW** starts a new billing period and charges the full new plan price immediately, with no proration. `swap()` now refreshes the period from iyzico.
- **New subscriptions** are synced once after creation, so `current_period_ends_at` is set immediately.

## Sandbox checks for the cashier-core engine (2026-10-11)

- **The first payment can save the card.** `registerCard=1` on a NON3D `/payment/auth` returns `cardUserKey` and `cardToken`.
  - Without `paymentCard.cardUserKey`, iyzico creates a **new** card user even when the email already has one. With it, the card is added to the existing user.
  - ⚠️ **3DS with `registerCard=1` does not work for us.** `/payment/v2/3dsecure/auth` returns no `cardUserKey`/`cardToken`, and the card did not show up under the customer's `cardUserKey` (browser test, 2026-10-11). The driver therefore stores the card with `/cardstorage/card` first and runs 3DS with the token.
  - **Card storage does not deduplicate.** Storing the same card again returns a new `cardToken`, so deleting the token after a failed 3DS is safe.
  - **Paying with an already stored card** in the checkout form returns no token. The driver matches the stored card on BIN and last four digits.
- **Lookup by our own key works.** `/payment/detail` with `paymentConversationId` returns:
  - a successful payment: `status=success`, `paymentStatus=SUCCESS`;
  - a declined payment: `status=failure`, `paymentStatus=FAILURE`, with the bank error code (e.g. 10051);
  - a key that was never sent: `errorCode 5087`, "Üye işyerine ait ödeme kaydı bulunamadı". The engine treats that as not found.
- **Renewals can be flagged.** A saved-card charge with `paymentGroup=SUBSCRIPTION` works.
- ⚠️ **iyzico does NOT reject a reused `conversationId`.** Sending the same request twice charged the card twice (two `paymentId`s). The engine must never resend an attempt whose outcome is unknown: it looks the payment up first, then retries with a **new** key.

## Architecture change (2026-10-11): cashier-core engine, iyzico as a driver

**The decision.** We no longer use iyzico's subscription API. Its limits rule out a Cashier-grade API:
- one plan per subscription;
- no proration;
- upgrades only within the same product and interval;
- a new reference after every upgrade;
- no resume after cancel;
- only 2 webhooks.

**The new design.** Subscriptions, invoices, proration, coupons, dunning and receipts are handled by **cashier-core**, a gateway-agnostic engine (`../cashier-core`). This package is now a driver that:
- stores cards (`/cardstorage`);
- charges them without 3DS for renewals (`/payment/auth`, `paymentGroup=SUBSCRIPTION`);
- runs 3DS and checkout-form payments;
- handles refunds (`/v2/payment/refund`);
- reconciles payments by `conversationId` (`/payment/detail`);
- verifies webhooks.

**What this changes in the matrix above.** Everything marked ❌ or 🟡 because of iyzico's subscription API (proration, quantities, multiple prices, trial overrides, anchors, resume, coupons, invoices) is now provided by cashier-core.

**Verified in the sandbox:** the live suite (5 tests) passes:
- card storage;
- a charge with signature verification;
- lookup by conversationId, including the not-found case;
- a partial refund and a soft decline;
- 3DS and checkout-form initialization;
- a subscription created, then upgraded with `swapAndInvoice` (a prorated charge), then renewed by `cashier:bill` with the saved card.
