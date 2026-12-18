# Host app integration

[Home](Home.md) › Host App Integration

The package gives drivers, one mirror table and a webhook pipeline. Everything about *what* is being paid for and *who* the merchant is belongs to the host app. This page lists what the app must build. The examples assume stancl/tenancy with a database per tenant, where a tenant is the merchant; class names such as `Payment` and `SyncPaymentAction` are the app's own.

> [!NOTE]
> Net OS is the reference host app. At the time of writing its pay-as-you-go branch still requires `^0.3.0`, so the code on this page is written against the v0.4.0 API and is not copied from it.

## Checklist

| # | What | Required |
| --- | --- | --- |
| 1 | Install, config, central + tenant migrations | yes |
| 2 | Queue worker for `payments.queue` | yes |
| 3 | `ResolvesPaymentContext` binding | yes |
| 4 | Connect / disconnect / onboarding refresh flow | yes |
| 5 | The app's own payment record | yes |
| 6 | Checkout creation | yes |
| 7 | Idempotent checkout sync (webhook + return page) | yes |
| 8 | Listener for `PaymentCheckoutUpdated` | yes |
| 9 | Listener for `PaymentRefunded` | yes, if refunds must show in the app |
| 10 | Showing invoices | optional |
| 11 | Discount code admin + validation | optional |
| 12 | Stripe Tax status of the account | recommended |
| 13 | Rate limiting of public endpoints | yes |
| 14 | Authorization | yes |
| 15 | Stripe event destinations and secrets | yes |

## 1. Configuration

Publish the config and set the connections. With a database per tenant:

```php
'connections' => [
    'central' => env('DB_CONNECTION', 'mysql'),
    // Null: the tenant connection that tenancy sets as default.
    'tenant' => null,
],
```

Register the tenant migration path in `config/tenancy.php`:

```php
'--path' => [database_path('migrations/tenant'), base_path('vendor/net-os/laravel-payments/database/migrations/tenant')],
```

The app can add keys of its own to the published config (defaults for new accounts, an invoice footer); the package ignores them. See [Configuration](Configuration.md).

## 2. Queue worker

`ProcessWebhookEventJob` runs on `payments.queue` (default `payments`). Without a worker on that queue nothing is processed. Schedule `payments:retry-webhooks` to pick up events that were never processed.

## 3. Binding

```php
// AppServiceProvider::register()
$this->app->bind(ResolvesPaymentContext::class, TenantPaymentContextResolver::class);
```

```php
class TenantPaymentContextResolver implements ResolvesPaymentContext
{
    public function current(): PaymentContext
    {
        $account = PaymentAccount::query()->forOwner(tenant())->current()->first();

        return new PaymentContext(
            provider: $account->provider ?? Provider::STRIPE,
            providerAccountId: $account?->provider_account_id,
        );
    }
}
```

- The owner of a `PaymentAccount` is the tenant model (`forOwner($tenant)`).
- Before an account is connected, `providerAccountId` is `null`; code paths that need an account get `AccountNotConnectedException` from the drivers, which the app turns into a validation message.

### Context for an existing payment

A payment must be handled on the account it was made with, even if the tenant connected another one since:

```php
$context = app(ResolvesPaymentContext::class)->current()->withAccount($payment->provider_account_id);
```

## 4. Connecting the merchant's Stripe account

```mermaid
sequenceDiagram
    autonumber
    actor Admin as Merchant admin
    participant API as Host app
    participant Pkg as Payments facade
    participant Stripe

    Admin->>API: connect payments
    alt current account exists
        API->>API: use it
    else a deactivated account exists
        API->>API: clear deactivated_at, SyncPaymentAccountAction
    else none
        API->>Pkg: accounts(ctx)->create(ctx, CreateAccountData + defaults)
        Pkg->>Stripe: create v2 account
        API->>API: PaymentAccount::create(status onboarding)
        API->>Pkg: updateBranding (logo) + updateLocales
        API->>API: SyncPaymentAccountAction(account, data)
    end
    API->>Pkg: onboardingUrl(ctx, returnUrl, signed refreshUrl)
    API-->>Admin: { url }
    Admin->>Stripe: onboarding
    Stripe-->>Admin: return to the app
    Admin->>API: open the account screen
    API->>API: SyncPaymentAccountAction
```

What the app decides:

- **Defaults** (`AccountDefaultsData`): statement descriptor, support details, locales and brand colors. The statement descriptor and support details can only be set on create.
- **Logo**: needs an existing account, so call `updateBranding()` after `create()`. Do not let a logo Stripe refuses block connecting.
- **Refresh URL**: an endpoint that mints a new onboarding link and redirects to it. Protect it, for example with a temporary signed route, and check that the signed tenant is the active one.
- **Disconnect**: call `DeactivatePaymentAccountAction`. The Stripe account stays with the account holder and can be reused on reconnect. A disconnect from the Stripe side (`account.application.deauthorized`) deactivates the row through the webhook job; that account cannot be reused.
- **Fresh state**: account webhooks keep the row in sync. Call `SyncPaymentAccountAction` yourself when the account screen is opened.

See [Accounts and Onboarding](Accounts-and-Onboarding.md).

## 5. The app's payment record

The package does not store checkouts. The app needs a table of its own with at least:

| Column | Filled from |
| --- | --- |
| `uuid` | app; used in URLs and as `metadata` on the checkout |
| `status` | app: pending, paid, expired, refunded |
| `provider`, `provider_account_id` | the context when the checkout is created |
| `provider_checkout_id` | `ProviderCheckoutData::$providerCheckoutId` |
| `provider_payment_id` | `ProviderCheckoutData::$providerPaymentId` when paid; `PaymentRefunded` is matched on it |
| `provider_invoice_id` | `ProviderCheckoutData::$providerInvoiceId` when paid |
| `total`, `discount_amount`, `tax_amount`, `currency` | `ProviderCheckoutData` when paid (`amountTotal`, `amountDiscount`, `amountTax`) |
| `refunded_amount` | `RefundedPaymentData::$amountRefunded` |
| `discount_code_id` | `payment_discount_codes.id` (no FK) |
| `expires_at`, `paid_at` | app |

To let a returning customer reuse their billing details, also keep `ProviderCheckoutData::$providerCustomerId` per customer and connected account.

## 6. Creating the checkout

```php
$context = app(ResolvesPaymentContext::class)->current();

if ($context->providerAccountId === null) {
    throw ValidationException::withMessages(['payment' => 'Payments are not available here yet.']);
}

// In a transaction: hold what is being sold and create the Payment with
// 'provider_account_id' => $context->providerAccountId, 'expires_at' => now()->addMinutes(31)

try {
    $checkout = Payments::checkouts($context)->create($context, new CreateCheckoutData(
        lineItems: array_map(fn (LineItem $line) => new CheckoutLineItemData(
            description: $line->description,
            unitAmount: $line->amount,          // full price, incl. tax
        ), $lines),
        currency: $payment->currency,
        customerEmail: $customer->email,
        successUrl: $paymentUrl,
        cancelUrl: $paymentUrl . '&cancelled=1',
        expiresAt: $payment->expires_at,
        providerPromotionCodeId: $payment->discountCode?->provider_promotion_code_id,
        description: $description,
        invoiceFooter: $invoiceFooter,
        metadata: ['tenant_id' => (string) tenant()->getTenantKey(), 'payment_uuid' => $payment->uuid],
        providerCustomerId: $customer->provider_customer_id,
    ));
} catch (ApiErrorException $exception) {
    // Release the hold and tell the customer the payment could not be started.
}

$payment->update(['provider_checkout_id' => $checkout->providerCheckoutId]);
```

Send full prices. Stripe subtracts the discount, calculates the tax and creates the invoice. Validate a discount code with `Payments::discounts()->validate()` before storing it on the payment.

## 7. Syncing a checkout (webhook and return page)

Run one action from the webhook listener and from the success page, whichever comes first:

1. Skip unless the payment is `pending` and has a `provider_checkout_id`.
2. `fetch()` the checkout with the payment's own context.
3. If still `OPEN` but past `expires_at`, `expire()` it (covers a lost `expired` webhook).
4. `EXPIRED`: release what was held.
5. `PAID`: in a transaction, `lockForUpdate()` the payment, re-check `pending`, store the amounts and the provider's payment, invoice and customer ids.
6. Then `Payments::discounts()->syncRedemptions($context, $code)` when the payment used a code.

A cancel page does the same sync first, then expires an open checkout, or keeps the payment if it turned out to be paid.

## 8. Listener for PaymentCheckoutUpdated

```php
class SyncPaymentOnCheckoutUpdated
{
    public function handle(PaymentCheckoutUpdated $event): void
    {
        $account = PaymentAccount::query()
            ->where('provider', $event->provider)
            ->where('provider_account_id', $event->providerAccountId)
            ->first();

        if (! $account?->owner instanceof Tenant) {
            return;
        }

        $account->owner->run(function () use ($event): void {
            $payment = Payment::query()->where('provider_checkout_id', $event->providerCheckoutId)->first();

            if ($payment !== null) {
                SyncPaymentAction::make()->handle($payment);
            }
        });
    }
}
```

The job that dispatches the event runs without tenancy, so the listener finds the tenant through the central `PaymentAccount`.

## 9. Listener for PaymentRefunded

The account holder refunds in the Stripe dashboard. The listener finds the payment by `$event->refund->providerPaymentId`, sets its refunded amount to `$event->refund->amountRefunded` (cumulative, so do not add) and marks it refunded when `$event->refund->isFullyRefunded`. It also does what a refund means in the app, such as freeing a booking. The example is on the [Refunds](Refunds.md#what-the-host-app-does) page.

To send the account holder to the place where they refund, use `Payments::accounts($context)->dashboardUrl($context)`.

## 10. Invoices

Stripe emails the invoice. To show it in the app, store `provider_invoice_id` and read the rest when needed:

```php
$invoice = Payments::invoices()->find($context, $payment->provider_invoice_id);
```

- `number` can be `null` right after the payment; read again later.
- `hostedUrl` and `pdfUrl` expire. Fetch them when the page is opened or the link is sent, not when the payment is stored.
- The package has no call to resend an invoice. An app that offers "send again" mails a fresh link itself.

## 11. Discount codes

- **List**: `Payments::discounts()->list($context)`, the codes of the current account.
- **Create**: validate in the app first (code format, uniqueness in `payment_discount_codes.code`, percentage 1 to 100, `validUntil >= validFrom`), then `create()`. Turn `AccountNotConnectedException` and Stripe errors into validation errors.
- **Update**: toggle with `setActive()`; update `name` and `description` on the model.
- **Validate**: `validate()` in the quote or booking endpoint; return `reason` to the customer.

## 12. Stripe Tax status

`Payments::accounts($context)->configuration($context)` returns `taxStatus` and `taxRegistrationCountries`. Every checkout uses Stripe Tax, so show the account holder when their tax setup in Stripe is not finished. See [Tax](Tax.md).

## 13. Rate limiting

Throttle every public endpoint that validates a discount code or creates a checkout. The package has no rate limiting.

## 14. Authorization

The package has no authorization: anyone who can call the facade can create checkouts and codes on the context's account. Put admin endpoints behind the app's own authentication and policies. Identify a payment on public pages by an unguessable id, such as a UUID. The onboarding refresh route relies on its signature.

## 15. Stripe setup

Create the two event destinations and put their secrets in `STRIPE_WEBHOOK_SECRET` and `STRIPE_THIN_WEBHOOK_SECRET`, next to `STRIPE_SECRET`. The snapshot destination needs the `checkout.session.*` events and `charge.refunded`. See [Webhooks](Webhooks.md#stripe-setup).
