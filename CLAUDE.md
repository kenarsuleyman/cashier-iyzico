# cashier-iyzico

The iyzico (iyzipay) **gateway driver for cashier-core** (`../cashier-core`).
- The subscription engine, invoices, dunning and proration live in cashier-core.
- This package implements `CashierCore\Contracts\Gateway` (`src/IyzicoGateway.php`) on iyzico's REST API.
- iyzico's own subscription API was deliberately removed. The decision is recorded in `docs/feature-matrix.md`, and the old code is in the git history.

## Reference material (in `.reference/`, which is gitignored)
- `.reference/iyzico-docs/tr/`: the full Turkish docs mirrored as markdown from docs.iyzico.com, including the OpenAPI JSON. **This is the source of truth.** `en/` is the English version.
- `.reference/iyzipay-php/`: the official SDK. **Use it as a reference only, not as a runtime dependency.**
- `.reference/cashier-stripe/`: Laravel Cashier Stripe 16.x, the API baseline.

## Rules
- **Always check iyzico behaviour against `.reference/iyzico-docs/tr/` before relying on the SDK or memory.** Behaviour observed in the sandbox overrides the docs. For example, subscription details come back under `data`, and a reused `conversationId` charges again.
- **Never resend an iyzico charge whose outcome is unknown.** `charge()` must return `ChargeResult::unknown()` on transport errors, 5xx responses or a response signature mismatch; the core then reconciles through `findPayment()`.
- `docs/feature-matrix.md` records what we support and what the sandbox showed.

## Development
- cashier-core is linked from `../cashier-core` through a path repository when that folder exists; otherwise it comes from Packagist.
- Tests: `php vendor/bin/phpunit`. The iyzico API is faked with `Http::fake()`; sign fake responses with `TestCase::signed()`.
- Live sandbox tests: `php vendor/bin/phpunit --group live`. Credentials are in the gitignored local `phpunit.xml`; the tests refuse to run with non-`sandbox-` keys. Never print the keys.
- Layout (see the README's "Code layout"):
  - `src/IyzicoGateway.php`: a thin contract implementation; `IyzicoGateway::make(IyzicoConfig)` wires everything.
  - `src/Operations/*`: the work (Cards, Payments, OnSessionPayments, Webhooks, Health).
  - `src/Api/IyzicoClient.php`: IYZWSv2 HTTP. Business failures come back as `IyzicoResponse`; only transport failures throw. It dispatches core `GatewayCalled` with card data masked.
  - `src/Api/Signature.php`: response, callback and webhook HMAC.
  - `src/Api/Requests/PaymentPayload.php`: buyer, address and basket.
  - `src/Mapping/ResultMapper.php`: decline mapping and `CardToken` building.
- Helpers stay in this driver. They are deliberately not shared with the other drivers.
- Driver data for on-session payments goes in `PendingAction::$state` (`flow`, `token`, `savedCard`), not in reference strings.
- Config: `IyzicoConfig::fromConfig()` validates it; there is an explicit `sandbox` flag, and `connections` for several merchant accounts (`iyzico:name`).
