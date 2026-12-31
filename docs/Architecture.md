# Architecture

[Home](Home.md) › Architecture

## Layers

| Layer | Namespace | Role |
| --- | --- | --- |
| Entry point | `NetOS\Payments\Payments`, facade `NetOS\Payments\Facades\Payments` | One method per capability; returns the capability's driver. |
| Managers | `NetOS\Payments\Managers\*` | One `Illuminate\Support\Manager` per capability; creates and caches drivers. |
| Contracts | `NetOS\Payments\Contracts\*` | The interface every driver of a capability implements, plus `ResolvesPaymentContext`, which the host app implements. |
| Drivers | `NetOS\Payments\Drivers\Stripe\*` | Talk to Stripe. |
| Data | `NetOS\Payments\Data\*` | `spatie/laravel-data` DTOs in and out of drivers. |
| Enums | `NetOS\Payments\Enums\*` | Provider, statuses, code types. |
| Models | `NetOS\Payments\Models\*` | Eloquent models of the package's tables, on the central or tenant connection. |
| Webhooks | `Http\Controllers\WebhookController`, `Jobs\ProcessWebhookEventJob` | Receive, store and process provider events. |
| Actions | `NetOS\Payments\Actions\SyncPaymentAccountAction`, `DeactivatePaymentAccountAction` | Copy the provider's account state to `payment_accounts`; stop using an account. |
| Events | `NetOS\Payments\Events\*` | `PaymentCheckoutUpdated`, `PaymentRefunded`, `PaymentAccountUpdated` for the host app. |
| Exceptions | `NetOS\Payments\Exceptions\AccountNotConnectedException` | Thrown when a call needs an account and the context has none. |
| Console | `NetOS\Payments\Console\RetryWebhookEventsCommand` | `payments:retry-webhooks`, requeues failed or unprocessed webhook events. |

## The entry point

`NetOS\Payments\Payments` is a singleton that receives the five managers through its constructor. The facade `Payments` proxies to it.

```php
class Payments
{
    public function accounts(PaymentContext $context): ManagesAccounts;      // by provider
    public function checkouts(PaymentContext $context): ProcessesCheckouts;  // by provider
    public function invoices(): ProvidesInvoices;                            // by config
    public function discounts(): ManagesDiscountCodes;                       // by config
    public function webhooks(Provider $provider = Provider::STRIPE): TranslatesWebhooks;
}
```

`accounts()` and `checkouts()` use the context to pick the driver. Every driver method of accounts, checkouts, invoices and discount codes takes the context again as its first argument and reads the account id from it.

## One manager per capability

| Manager | Driver name comes from | Drivers (`create{Name}Driver`) | Constructor input |
| --- | --- | --- | --- |
| `AccountManager` | `$context->provider->value` | `stripe` → `StripeAccountDriver` | `StripeClient`, `payments.stripe.country`, `payments.stripe.currency` |
| `CheckoutManager` | `$context->provider->value` | `stripe` → `StripeCheckoutDriver` | `StripeClient` |
| `InvoiceManager` | `payments.drivers.invoices` (default `stripe`) | `stripe` → `StripeInvoiceDriver` | `StripeClient` |
| `DiscountCodeManager` | `payments.drivers.discount_codes` (default `stripe`) | `stripe` → `StripeDiscountCodeDriver` | `StripeClient` |
| `WebhookManager` | `$provider->value` (the route segment) | `stripe` → `StripeWebhookDriver` | `payments.stripe.webhook_secrets.snapshot`, `.thin` |

Because they extend `Illuminate\Support\Manager`:

- a driver is created the first time it is requested and then cached in the manager for the lifetime of the manager (the service provider binds the managers as container singletons, so effectively for the lifetime of the process);
- drivers must therefore be stateless across merchants, which is why everything merchant-specific comes in through `PaymentContext`;
- custom drivers can be added with `extend()` (see [Extending](Extending.md)).

`StripeClient` is a container singleton built once from `payments.stripe.secret`. Checkout, invoice and discount code calls, and the tax settings and registrations the account driver reads, pass `['stripe_account' => $accountId]` per request, so one client serves all merchants. Accounts v2 calls are made as the platform with the account id as an argument (`accounts->retrieve`, `accounts->update`, `accountLinks->create(['account' => ...])`), and the logo upload for branding is a platform-owned file.

## How a driver is picked

```mermaid
flowchart TD
    Call["Payments::X(...)"] --> Kind{Capability}
    Kind -->|accounts, checkouts| Prov["$context->provider->value"]
    Kind -->|invoices| Inv["config('payments.drivers.invoices')"]
    Kind -->|discounts| Disc["config('payments.drivers.discount_codes')"]
    Kind -->|webhooks| WP["$provider->value (route segment)"]
    Prov & Inv & Disc & WP --> Mgr["Manager::driver(name)"]
    Mgr --> Cached{Cached?}
    Cached -->|yes| Driver[Driver instance]
    Cached -->|no| Create["create{Name}Driver() or the extend() callback"] --> Driver
```

Accounts, checkouts and webhooks follow the provider, so they change per context. Invoices and discount codes follow config, so one driver serves the whole application.

## What the checkout does

Tax, discount codes and invoices are not separate steps around the checkout: `StripeCheckoutDriver::create()` turns them on inside every Checkout Session.

| Concern | In the session |
| --- | --- |
| Tax | `automatic_tax.enabled` (Stripe Tax); `taxBehavior` says whether prices include it. |
| Discount code | `discounts: [{ promotion_code }]` when `CreateCheckoutData::$providerPromotionCodeId` is given. Stripe's own code field is never offered. |
| Invoice | `invoice_creation.enabled`; Stripe creates, numbers and emails it. |
| Billing details | `billing_address_collection: required` and `tax_id_collection.enabled`; returned as `ProviderCheckoutData::$customer`. |

See [Checkout](Checkout.md).

## Request lifecycles

### Taking a payment

```mermaid
sequenceDiagram
    autonumber
    participant Customer
    participant App as Host app
    participant Pkg as Payments facade
    participant Stripe
    participant WH as WebhookController
    participant Job as ProcessWebhookEventJob

    App->>Pkg: discounts()->validate(ctx, code)
    App->>Pkg: checkouts(ctx)->create(ctx, CreateCheckoutData)
    Pkg->>Stripe: checkout.sessions.create (stripe_account)
    Stripe-->>Pkg: Session
    Pkg-->>App: ProviderCheckoutData (url)
    App-->>Customer: redirect to url
    Customer->>Stripe: pays
    Stripe-->>Customer: invoice and receipt by email
    Stripe->>WH: checkout.session.completed (snapshot)
    WH->>WH: verify, store payment_webhook_events
    WH->>Job: dispatch (payments queue)
    WH-->>Stripe: 204
    Job->>App: PaymentCheckoutUpdated
    App->>Pkg: checkouts(ctx)->fetch(ctx, id)
    App->>Pkg: discounts()->syncRedemptions(ctx, code)
    App->>Pkg: invoices()->find(ctx, providerInvoiceId)
```

### A refund

```mermaid
sequenceDiagram
    autonumber
    actor Holder as Account holder
    participant Stripe
    participant WH as WebhookController
    participant Job as ProcessWebhookEventJob
    participant App as Host app

    Holder->>Stripe: refunds the payment in the dashboard
    Stripe->>WH: charge.refunded (snapshot)
    WH->>WH: verify, store
    WH->>Job: dispatch
    Job->>Job: refundedPayment(event)
    Job->>App: PaymentRefunded
    App->>App: update its own payment record
```

### Account updates

```mermaid
sequenceDiagram
    autonumber
    participant Stripe
    participant WH as WebhookController
    participant Job as ProcessWebhookEventJob
    participant Sync as SyncPaymentAccountAction
    participant App as Host app

    Stripe->>WH: v2.core.account[...] (thin)
    WH->>WH: verify with thin secret, store
    WH->>Job: dispatch
    Job->>Job: isAccountEvent(type)
    Job->>Sync: handle(PaymentAccount)
    Sync->>Stripe: v2.core.accounts.retrieve
    Sync->>Sync: update status, capabilities, requirements
    Sync->>App: PaymentAccountUpdated
```

## Statelessness and long-running workers

- Drivers keep no per-merchant state. `PaymentContext` is a `final readonly` class.
- The `StripeClient` singleton holds only the platform secret.

This is what makes the package safe to use from Octane workers and queue workers that serve many tenants.

## Directory layout

```
config/payments.php
database/migrations/                    central: payment_accounts, payment_webhook_events
database/migrations/tenant/             tenant: payment_discount_codes
routes/webhooks.php                     POST {webhook_path}/{provider}
src/
  Actions/DeactivatePaymentAccountAction.php
  Actions/SyncPaymentAccountAction.php
  Console/RetryWebhookEventsCommand.php payments:retry-webhooks
  Contracts/                            6 interfaces
  Data/                                 14 DTOs
  Drivers/Stripe/                       accounts, checkout, discount codes, invoices, webhooks
  Enums/                                5 enums
  Events/                               3 events
  Exceptions/AccountNotConnectedException.php
  Facades/Payments.php
  Http/Controllers/WebhookController.php
  Jobs/ProcessWebhookEventJob.php
  Managers/                             5 managers
  Models/                               3 models + UsesTenantConnection
  PaymentContext.php
  Payments.php
  PaymentsServiceProvider.php
tests/                                  Pest suite, see Testing
```
