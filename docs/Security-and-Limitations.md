# Security notes and known limitations

[Home](Home.md) › Security and Limitations

Until 1.0 the API may change between minor versions. This page lists what the package does not do and what the host app is responsible for. File references are relative to the repository root.

## Status

- **Tests**: a Pest suite with a recorded fake of Stripe's API runs in GitHub Actions; it does not call Stripe itself. See [Testing](Testing.md).
- **API may change**: class names, DTO fields, config keys and migrations can change without a deprecation path.
- **One provider**: only Stripe drivers exist.
- **No mail**: the package sends no mail. Stripe emails the invoice and the receipt.

## Security notes

### Webhooks

- Signatures are verified for both payload styles with Stripe's SDK and the default tolerance of 300 seconds (`src/Drivers/Stripe/StripeWebhookDriver.php`). Keep both signing secrets out of version control.
- The route has no middleware group (`routes/webhooks.php`): no throttle and no CSRF. That is normal for webhooks, but add rate limiting at the edge if the endpoint is exposed to abuse. In a multi-domain tenancy setup the route answers on every domain the app serves.
- Every verified event is stored, including types the package ignores. `payment_webhook_events.payload` can contain customer names, emails and addresses from Stripe objects. The package never prunes it; define a retention policy in the app.
- Processing happens on a queue without tenancy. Listeners must derive the tenant from `PaymentAccount` (central) and must not trust ids in event metadata for authorization.

### Discount codes

- `validate()` reveals whether a code exists and why it is invalid. **Rate limiting is the host app's job**: throttle every endpoint that calls it (quotes, bookings, checkout creation).
- **Codes must have enough entropy** if they are not meant to be public. A short code like `SUMMER` is guessable through any validation endpoint.
- `validate()` reads the mirror, not Stripe (`src/Drivers/Stripe/StripeDiscountCodeDriver.php`). A used one-time code is only reported as used after `syncRedemptions()` copied Stripe's count. Stripe enforces `max_redemptions` itself.
- A code's `valid_from` is not known to Stripe; it is only stored in the mirror. Stripe Checkout therefore never offers Stripe's own code field (`src/Drivers/Stripe/StripeCheckoutDriver.php`), and a code is only applied through `providerPromotionCodeId`. The start date is enforced by `validate()` alone, so only pass the promotion code of a code that `validate()` accepted.

### Invoice links

- `InvoiceData::$hostedUrl` and `$pdfUrl` are Stripe's links. Anyone holding one can open the invoice, with the customer's name, address and tax id, until Stripe expires it. Hand them only to the customer or the account holder, and fetch them when needed instead of storing them.

### Accounts

- `BrandingData::$logoPath` must be a readable local file (`src/Drivers/Stripe/StripeAccountDriver.php`). URLs and stream wrappers (anything like `scheme://`) are rejected with a `RuntimeException`, so the driver cannot be used to fetch remote locations. Still never pass a path from user input: any readable file on the server would be uploaded to Stripe.
- The onboarding `refreshUrl` must point at an endpoint that only authorized callers can reach (for example a signed route), because it mints a fresh onboarding link for the account.
- The package has **no authorization** layer. Anything that can call the facade with a context can create checkouts and codes on that account. Authorize in the app before calling it.

### Money handling

- All amounts are integers in minor units, tax-inclusive. The package does not validate amounts, currencies or percentages; Stripe rejects some invalid values. `StripeCheckoutDriver::create()` does check one thing before calling Stripe: `expiresAt` must be 30 minutes to 24 hours ahead (`InvalidArgumentException`).
- Checkouts are direct charges on the connected account. The account itself is created with `fees_collector` and `losses_collector` set to `stripe` (`defaults.responsibilities`). The platform takes no application fee in this version.
- Refunds are made by the account holder in their own Stripe dashboard. The package cannot move money back.

## Known limitations

| Area | Limitation |
| --- | --- |
| Installation | The tenant migration is not auto-loaded; `loadMigrationsFrom()` only loads `database/migrations` (`src/PaymentsServiceProvider.php`). Publish it with the `payments-migrations` tag or point the tenancy package at `database/migrations/tenant` in the package. |
| Installation | No migration from the v0.3 schema; the package ships create migrations only. |
| Accounts | `create()` does not persist a `PaymentAccount`; the app must. No method to update the display name, statement descriptor or support details after creation. Deactivating only changes the local row; nothing is disconnected at Stripe. |
| Accounts | One country and default currency for all accounts (`payments.stripe.country`, `.currency`). |
| Checkout | `mode: payment` only (no subscriptions, no setup). No application fees, no `on_behalf_of`, no payment method configuration. |
| Tax | Always Stripe Tax with tax-inclusive prices; no setting and no driver. The package does not check the account's tax status before creating a checkout. |
| Discounts | Percentage discounts only. `code` is not unique; `validate()` prefers the active one. |
| Discounts | The mirror's `times_redeemed` only follows Stripe through `syncRedemptions()`, `setActive()`, `sync()` and the discount code webhooks. |
| Invoices | Read-only (`find()`). No credit notes, no resend. `number` and the links can be `null` until Stripe finalized the invoice. The links expire. |
| Refunds | Not started from the package. Only `charge.refunded` is reported (`src/Drivers/Stripe/StripeWebhookDriver.php`); a refund that fails or is canceled afterwards is not. A refunded one-time code stays used. |
| Drivers | `config('payments.drivers')` names one invoice and one discount code driver for the whole app, not per merchant or provider. |
| Webhooks | No pruning of `payment_webhook_events`. Events that still fail after the job's 5 tries are only retried by `payments:retry-webhooks` or a redelivery. |
| Multi-tenancy | Assumes the app owns tenancy. The package has no notion of tenants beyond the two connections. |

## Responsibilities of the host app

| Concern | Package | Host app |
| --- | --- | --- |
| Who the merchant is | | `ResolvesPaymentContext` |
| Persisting accounts | `SyncPaymentAccountAction` updates rows; `DeactivatePaymentAccountAction` deactivates them, also on `account.application.deauthorized` | creating rows, deciding when to disconnect, reconnect |
| What is being paid for | | own payment records |
| Tax | `automatic_tax` in every checkout | showing the account's tax status; the account holder sets up Stripe Tax |
| Invoices | `find()` | storing the invoice id, showing fresh links |
| Refunds | `PaymentRefunded` | updating its payment record; the account holder refunds in Stripe |
| Discount code usage count | `syncRedemptions()` | calling it after a paid checkout |
| Idempotent payment state changes | dedup of webhook events | row locks, status checks |
| Tenancy for webhook listeners | | yes |
| Authorization | | yes |
| Rate limiting of code validation | | yes |
| Retention of webhook payloads | | yes |
