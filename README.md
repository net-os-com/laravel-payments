# Laravel Payments

[![run-tests](https://github.com/net-os-com/laravel-payments/actions/workflows/run-tests.yml/badge.svg)](https://github.com/net-os-com/laravel-payments/actions/workflows/run-tests.yml)

`net-os/laravel-payments` is a driver-based payments layer for multi-tenant Laravel applications. It gives an application one API for connected merchant accounts, hosted checkouts, invoices and discount codes, and a webhook pipeline that reports paid checkouts, refunds and account changes.

Everything runs through Stripe: Stripe Connect holds the accounts, Stripe Checkout takes the money, Stripe Tax calculates the tax, and Stripe creates and emails the invoice. Each capability still has its own contract and manager, so another provider or an implementation inside the application can be plugged in later (see [Extending](docs/Extending.md)). The package is extracted from Net OS, a workplace management platform, which is its reference host app.

> [!NOTE]
> **Version 0.x.** Until 1.0 the public API, config keys and database schema may change between minor versions. v0.4.0 is a breaking release, see [Upgrading from 0.3](#upgrading-from-03). Review the [known limitations](#known-limitations) before going to production.

## Contents

- [Why](#why)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration reference](#configuration-reference)
- [Core concepts](#core-concepts)
- [Quick start](#quick-start)
- [The contract the host app implements](#the-contract-the-host-app-implements)
- [Webhooks](#webhooks)
- [Events](#events)
- [Known limitations](#known-limitations)
- [Upgrading from 0.3](#upgrading-from-03)
- [Documentation (wiki)](#documentation-wiki)
- [Testing](#testing)
- [License](#license)

## Why

A platform that lets many merchants (tenants) take payments needs the same flows for every merchant: connect an account, send a customer to a payment page, hear when it is paid or refunded, and show the invoice.

The package splits this into **capabilities** (accounts, checkouts, invoices, discount codes, webhooks). Each capability has a contract and a **manager** with a Stripe **driver**. The application talks to the contracts through the `Payments` facade and never to Stripe's SDK.

Drivers keep no state: every call receives a `PaymentContext` that says whose money is handled. That keeps them safe in long-running workers (Octane, queue workers) and in multi-tenant apps where the merchant changes per request or job.

## Requirements

| Requirement | Version |
| --- | --- |
| PHP | `^8.4` |
| Laravel | 12 or 13 (`laravel/framework: ^12.0\|^13.0`) |
| `spatie/laravel-data` | `^4.0` |
| `lorisleiva/laravel-actions` | `^2.8` |
| `stripe/stripe-php` | `^22.1` (Accounts v2 and thin events) |
| A queue worker | Processes inbound webhooks on the `payments` queue (configurable) |
| Stripe | A platform account with Connect enabled; Stripe Tax on the connected accounts |

Multi-tenancy is optional. The package was built for [`stancl/tenancy`](https://tenancyforlaravel.com) with a database per tenant, but it only knows about two database connections (`central` and `tenant`), which can both be the default connection in a single-database app.

## Installation

### 1. Require the package

The package is on [Packagist](https://packagist.org/packages/net-os/laravel-payments):

```bash
composer require net-os/laravel-payments
```

### 2. Service provider and facade

Both are auto-discovered through `extra.laravel` in `composer.json`:

| Registered | Class |
| --- | --- |
| Service provider | `NetOS\Payments\PaymentsServiceProvider` |
| Facade alias `Payments` | `NetOS\Payments\Facades\Payments` |

The service provider:

- merges `config/payments.php` under the `payments` key;
- binds the five capability managers as singletons, so a driver added with `extend()` is the one the facade uses;
- binds `NetOS\Payments\Payments` as a singleton (the facade's root);
- binds `Stripe\StripeClient` as a singleton, built with `payments.stripe.secret`;
- loads the **central** migrations from `database/migrations` (not the `tenant` subdirectory);
- loads the webhook route `POST {webhook_path}/{provider}`;
- registers the `payments:retry-webhooks` command (in the console).

### 3. Publish the config and migrations (optional)

```bash
php artisan vendor:publish --tag=payments-config
php artisan vendor:publish --tag=payments-migrations
```

`payments-config` copies `config/payments.php` to your app; `payments-migrations` copies `database/migrations`, including the `tenant` subdirectory, to your app's `database/migrations`. The central migrations are also loaded from the package without publishing.

### 4. Migrations: central vs tenant

The package has two groups of migrations:

| Group | Path in the package | Tables | Connection |
| --- | --- | --- | --- |
| Central | `database/migrations` | `payment_accounts`, `payment_webhook_events` | `payments.connections.central` |
| Tenant | `database/migrations/tenant` | `payment_discount_codes` | `payments.connections.tenant` |

The central migrations are loaded automatically and run with `php artisan migrate`.

The tenant migration is **not** loaded automatically. Register its path wherever your app runs tenant migrations. Alternatively, publish it with the `payments-migrations` tag; it then lands in your app's `database/migrations/tenant`.

**stancl/tenancy (database per tenant):** add the path to `migration_parameters` in `config/tenancy.php`:

```php
'migration_parameters' => [
    '--force' => true,
    '--path' => [
        database_path('migrations/tenant'),
        base_path('vendor/net-os/laravel-payments/database/migrations/tenant'),
    ],
    '--realpath' => true,
],
```

Then `php artisan tenants:migrate` creates the tenant table in every tenant database.

**Single database:** load the tenant path as well, for example in a service provider:

```php
$this->loadMigrationsFrom(base_path('vendor/net-os/laravel-payments/database/migrations/tenant'));
```

### 5. Bind the contract

The app must bind `ResolvesPaymentContext`. See [The contract the host app implements](#the-contract-the-host-app-implements).

### 6. Run a queue worker for `payments`

Webhooks are stored by the controller and processed by `ProcessWebhookEventJob` on the queue from `payments.queue` (default `payments`). Make sure a worker listens to it, for example `php artisan queue:work --queue=payments,default`.

## Configuration reference

All keys live in `config/payments.php`.

| Key | Env var | Default | Purpose |
| --- | --- | --- | --- |
| `connections.central` | `PAYMENTS_CENTRAL_CONNECTION` | `null` | Connection of `PaymentAccount` and `PaymentWebhookEvent` and of the central migrations. `null` means the default connection. |
| `connections.tenant` | `PAYMENTS_TENANT_CONNECTION` | `null` | Connection of `PaymentDiscountCode` and of the tenant migration. `null` means the default connection, which with stancl/tenancy is the current tenant's database. |
| `drivers.invoices` | `PAYMENTS_INVOICE_DRIVER` | `stripe` | The driver `Payments::invoices()` returns. |
| `drivers.discount_codes` | `PAYMENTS_DISCOUNT_CODE_DRIVER` | `stripe` | The driver `Payments::discounts()` returns. |
| `queue` | `PAYMENTS_QUEUE` | `payments` | Queue of `ProcessWebhookEventJob`. |
| `webhook_path` | (none) | `payments/webhooks` | Prefix of the webhook route; the route is `POST {webhook_path}/{provider}`. |
| `stripe.secret` | `STRIPE_SECRET` | `null` | Secret key of the Stripe **platform** account. |
| `stripe.webhook_secrets.snapshot` | `STRIPE_WEBHOOK_SECRET` | `null` | Signing secret of the event destination for snapshot (v1) events of connected accounts. |
| `stripe.webhook_secrets.thin` | `STRIPE_THIN_WEBHOOK_SECRET` | `null` | Signing secret of the event destination for thin (v2) events. |
| `stripe.country` | `STRIPE_ACCOUNT_COUNTRY` | `nl` | Country of new connected accounts. |
| `stripe.currency` | `STRIPE_ACCOUNT_CURRENCY` | `eur` | Default currency of new connected accounts. |

A published config may contain extra app-specific keys; the package itself does not read them.

## Core concepts

The short version; the [wiki](#documentation-wiki) has the details.

### PaymentContext

`NetOS\Payments\PaymentContext` is an immutable value object passed into every driver call:

```php
final readonly class PaymentContext
{
    public function __construct(
        public Provider $provider,           // Provider::STRIPE
        public ?string $providerAccountId,   // the merchant's account, null before connecting
    ) {}

    public function withAccount(?string $providerAccountId): self;
    public function requireAccount(): string;   // throws AccountNotConnectedException without an account
}
```

### Capabilities, managers and drivers

| Capability | Facade method | Contract | Driver picked by |
| --- | --- | --- | --- |
| Accounts | `Payments::accounts($context)` | `ManagesAccounts` | `$context->provider` |
| Checkouts | `Payments::checkouts($context)` | `ProcessesCheckouts` | `$context->provider` |
| Invoices | `Payments::invoices()` | `ProvidesInvoices` | `config('payments.drivers.invoices')` |
| Discount codes | `Payments::discounts()` | `ManagesDiscountCodes` | `config('payments.drivers.discount_codes')` |
| Webhooks | `Payments::webhooks($provider)` | `TranslatesWebhooks` | the `{provider}` route segment |

Each manager extends `Illuminate\Support\Manager`, so drivers are created once per manager and can be added with `extend()`. Only Stripe drivers ship with the package.

### What Stripe does

| Concern | Where it happens |
| --- | --- |
| Tax | Stripe Tax inside Checkout (`automatic_tax`). Prices include tax unless `taxBehavior` is `EXCLUSIVE`. There is no tax driver; `Payments::accounts($context)->configuration($context)` reports the account's Stripe Tax status and registrations. |
| Discount codes | A Stripe coupon with a promotion code on the connected account, mirrored in `payment_discount_codes`. Checkout applies the code. |
| Invoices | Stripe creates, numbers and emails the invoice inside Checkout. The app reads it with `find()`. |
| Refunds | The account holder refunds in the Stripe dashboard. The package reports it with the `PaymentRefunded` event. |

## Quick start

All examples use the facade. Inject `ResolvesPaymentContext` (or call `app(ResolvesPaymentContext::class)`) to get the current context.

### Connect a merchant account (Stripe Connect, Accounts v2)

```php
use NetOS\Payments\Actions\SyncPaymentAccountAction;
use NetOS\Payments\Contracts\ResolvesPaymentContext;
use NetOS\Payments\Data\AccountDefaultsData;
use NetOS\Payments\Data\BrandingData;
use NetOS\Payments\Data\CreateAccountData;
use NetOS\Payments\Enums\PaymentAccountStatus;
use NetOS\Payments\Enums\Provider;
use NetOS\Payments\Facades\Payments;
use NetOS\Payments\Models\PaymentAccount;

$context = app(ResolvesPaymentContext::class)->current();

$data = Payments::accounts($context)->create($context, new CreateAccountData(
    displayName: $merchant->name,
    email: $user->email,
    metadata: ['merchant_id' => (string) $merchant->getKey()],
    defaults: new AccountDefaultsData(
        statementDescriptor: 'ACME DESKS',      // only writable before onboarding
        supportEmail: $user->email,              // only writable before onboarding
        locales: ['en-US'],
        branding: new BrandingData(primaryColor: '#0A2D51'),
    ),
));

// The package stores nothing by itself: the app creates the record.
$account = PaymentAccount::query()->create([
    'owner_type' => $merchant->getMorphClass(),
    'owner_id' => (string) $merchant->getKey(),
    'provider' => Provider::STRIPE,
    'provider_account_id' => $data->providerAccountId,
    'status' => PaymentAccountStatus::ONBOARDING,
]);
SyncPaymentAccountAction::make()->handle($account, $data);

// Send the account holder to Stripe's hosted onboarding.
$context = $context->withAccount($account->provider_account_id);
$url = Payments::accounts($context)->onboardingUrl(
    $context,
    returnUrl: 'https://app.example.com/settings/payments',
    refreshUrl: 'https://api.example.com/payments/onboarding/refresh', // must mint a new link
);
```

### Create a checkout

```php
use Carbon\CarbonImmutable;
use NetOS\Payments\Data\CheckoutLineItemData;
use NetOS\Payments\Data\CreateCheckoutData;
use NetOS\Payments\Facades\Payments;

$context = app(ResolvesPaymentContext::class)->current();

$checkout = Payments::checkouts($context)->create($context, new CreateCheckoutData(
    lineItems: [
        new CheckoutLineItemData(
            description: 'Desk 4.12, Mon 9 Nov 09:00 - 12:00',
            unitAmount: 2400,          // minor units, incl. tax
            quantity: 1,
        ),
    ],
    currency: 'eur',
    customerEmail: 'guest@example.com',
    successUrl: 'https://app.example.com/pay/'.$payment->uuid,
    cancelUrl: 'https://app.example.com/pay/'.$payment->uuid.'?cancelled=1',
    expiresAt: CarbonImmutable::now()->addMinutes(31),   // 30 minutes to 24 hours ahead
    providerPromotionCodeId: null,     // a validated code's provider_promotion_code_id
    description: 'Desk booking',
    invoiceFooter: 'Thank you for booking.',
    metadata: ['payment_uuid' => $payment->uuid],
    providerCustomerId: null,          // a returning customer's id from an earlier checkout
    buttonColor: '#0A2D51',            // null uses the branding of the account
));

return redirect()->away($checkout->url);
```

Later, `fetch()` returns the current state and `expire()` ends an open checkout:

```php
$checkout = Payments::checkouts($context)->fetch($context, $checkoutId);   // CheckoutStatus::OPEN|PAID|EXPIRED
$checkout = Payments::checkouts($context)->expire($context, $checkoutId);
```

A paid checkout reports `providerPaymentId`, `providerInvoiceId`, `providerCustomerId`, the amounts and the billing details the customer entered (`ProviderCheckoutData::$customer`).

### Discount codes

Create a code:

```php
use NetOS\Payments\Data\CreateDiscountCodeData;
use NetOS\Payments\Enums\DiscountCodeType;

$code = Payments::discounts()->create($context, new CreateDiscountCodeData(
    type: DiscountCodeType::ONE_TIME,
    name: 'Welcome',
    description: null,
    code: 'welcome-2026',              // stored in capitals
    percentOff: 20,
    validFrom: CarbonImmutable::today(),
    validUntil: null,                  // inclusive; null = no end date
    createdBy: $user->id,
));
```

Validate what the customer typed, pass the code to the checkout, and copy Stripe's usage count once the checkout is paid:

```php
$result = Payments::discounts()->validate($context, $typedCode);   // DiscountValidationData

if (! $result->isValid) {
    return back()->withErrors(['code' => $result->reason]);
}

// In CreateCheckoutData:
//     providerPromotionCodeId: $result->discountCode->provider_promotion_code_id,

// After the checkout is paid:
Payments::discounts()->syncRedemptions($context, $result->discountCode);
```

### Invoices

Stripe creates the invoice. Read it when you need to show or link it:

```php
$invoice = Payments::invoices()->find($context, $checkout->providerInvoiceId);
// InvoiceData: providerInvoiceId, number, status, hostedUrl, pdfUrl
```

Stripe's `hostedUrl` and `pdfUrl` expire. Store the invoice id and fetch the links when they are needed.

### Refunds

There is no refund call. The account holder refunds a payment in the Stripe dashboard, and the app hears about it through the `PaymentRefunded` event. See [Events](#events) and [Refunds](docs/Refunds.md).

## The contract the host app implements

| Contract | Method | Purpose |
| --- | --- | --- |
| `NetOS\Payments\Contracts\ResolvesPaymentContext` | `current(): PaymentContext` | The context of the current account holder (current tenant, team, user, ...). |

The package itself never resolves this contract; the app uses it to build contexts and pass them to the facade. Binding it gives the app one place to do so.

```php
// AppServiceProvider::register()
$this->app->bind(ResolvesPaymentContext::class, TenantPaymentContextResolver::class);
```

```php
use NetOS\Payments\Contracts\ResolvesPaymentContext;
use NetOS\Payments\Enums\Provider;
use NetOS\Payments\Models\PaymentAccount;
use NetOS\Payments\PaymentContext;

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

The [host app integration guide](docs/Host-App-Integration.md) lists everything the app has to build.

## Webhooks

### Route

The package registers `POST /{webhook_path}/{provider}`, named `payments.webhooks`. With the defaults that is:

```
POST https://your-app.example.com/payments/webhooks/stripe
```

The route is loaded without a middleware group (no session, no CSRF, no throttle). An unknown `{provider}` returns 404, a bad signature or payload returns 400, and an accepted event returns 204.

### What happens

1. `StripeWebhookDriver::translate()` verifies the signature and maps the request to `ProviderEventData`.
2. The controller stores it in `payment_webhook_events` (unique per provider and event id) and queues it while it is unprocessed. A duplicate delivery of an already processed event is acknowledged and not processed again; a redelivery of an event that was never processed is queued again.
3. `ProcessWebhookEventJob` runs on the `payments` queue:
   - `checkout.session.*` events dispatch `PaymentCheckoutUpdated`;
   - `charge.refunded` events dispatch `PaymentRefunded`;
   - `v2.core.account*` events re-sync the matching `PaymentAccount` with `SyncPaymentAccountAction`, which dispatches `PaymentAccountUpdated`;
   - `account.application.deauthorized` events deactivate the matching `PaymentAccount` with `DeactivatePaymentAccountAction`, which dispatches `PaymentAccountUpdated`;
   - events without a connected account, and all other types, are stored and skipped;
   - a failing event is tried up to 5 times (backoff 10, 60, 300 and 900 seconds).

`php artisan payments:retry-webhooks --older-than=10` queues stored events that are still unprocessed after the given number of minutes (default 10). It is safe to run on a schedule.

The job does not initialize tenancy. Listeners look up the `PaymentAccount` by provider account id and switch to its owner themselves.

### Stripe event destinations

Create two event destinations in the Stripe dashboard (Developers, Webhooks), both pointing at the route above:

| Destination | Events from | Payload style | Events to select | Secret goes in |
| --- | --- | --- | --- | --- |
| Connected accounts | Connected accounts | Snapshot | `checkout.session.completed`, `checkout.session.expired`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed`, `charge.refunded`, `account.application.deauthorized`, `account.updated`, `tax.settings.updated` | `STRIPE_WEBHOOK_SECRET` |
| Accounts v2 | Your account | Thin | `v2.core.account.updated` and the `v2.core.account[...]` events you need (e.g. requirements and capability status updates) | `STRIPE_THIN_WEBHOOK_SECRET` |

Both payload styles share one route: the driver recognizes a thin event by `"object": "v2.core.event"` and checks it against the thin secret; everything else is checked against the snapshot secret.

### Local development with the Stripe CLI

```bash
# Snapshot events of connected accounts
stripe listen --forward-connect-to http://localhost:8000/payments/webhooks/stripe \
  --events checkout.session.completed,checkout.session.expired,charge.refunded,account.application.deauthorized,account.updated,tax.settings.updated

# Thin (v2) events
stripe listen --forward-thin-to http://localhost:8000/payments/webhooks/stripe \
  --thin-events 'v2.core.account.updated'
```

Each `stripe listen` session prints a `whsec_...` signing secret; put it in the matching env var. Flag names depend on your CLI version, check `stripe listen --help`.

See [Webhooks](docs/Webhooks.md) for the full flow.

## Events

| Event | Dispatched by | Properties | Use it to |
| --- | --- | --- | --- |
| `NetOS\Payments\Events\PaymentCheckoutUpdated` | `ProcessWebhookEventJob`, for every `checkout.session.*` event of a connected account | `Provider $provider`, `string $providerAccountId`, `string $providerCheckoutId` | Fetch the checkout and update whatever was being paid for (the package does not know that). |
| `NetOS\Payments\Events\PaymentDiscountCodeChanged` | `ProcessWebhookEventJob`, for every coupon and promotion code event of a connected account | `Provider $provider`, `string $providerAccountId`, `DiscountCodeChangeData $change` | Select the tenant and call `Payments::discounts()->applyChange()`. See [Discount codes](docs/Discount-Codes.md#codes-created-in-stripe). |
| `NetOS\Payments\Events\PaymentRefunded` | `ProcessWebhookEventJob`, for every `charge.refunded` event of a connected account | `Provider $provider`, `string $providerAccountId`, `RefundedPaymentData $refund` (`providerPaymentId`, `amountRefunded`, `isFullyRefunded`) | Update the app's own payment record. `amountRefunded` is everything refunded on the payment so far, not only this refund. |
| `NetOS\Payments\Events\PaymentAccountUpdated` | `SyncPaymentAccountAction`, on every sync (webhook or app-initiated), and `DeactivatePaymentAccountAction` when it deactivates an account | `PaymentAccount $account` | React to status changes (e.g. notify the merchant when onboarding completes). |

The events are dispatched synchronously inside the queue job (or wherever the sync runs). Make a listener `ShouldQueue` if it does slow work.

```php
use NetOS\Payments\Events\PaymentRefunded;
use NetOS\Payments\Models\PaymentAccount;

class UpdatePaymentOnRefunded
{
    public function handle(PaymentRefunded $event): void
    {
        $account = PaymentAccount::query()
            ->where('provider', $event->provider)
            ->where('provider_account_id', $event->providerAccountId)
            ->first();

        // With stancl/tenancy: $account->owner->run(fn () => ...);
        // Find the payment by $event->refund->providerPaymentId and set its refunded amount
        // to $event->refund->amountRefunded.
    }
}
```

## Known limitations

A short list; see [Security notes and known limitations](docs/Security-and-Limitations.md) for all of them with file references.

- Before 1.0 the API may change between minor versions. The tests use a fake of Stripe's API, not Stripe itself.
- Only Stripe drivers exist. `config('payments.drivers')` and `extend()` are the seams for other implementations; tax has no seam.
- Refunds cannot be started from the package. Only `charge.refunded` is reported; a refund that fails afterwards is not.
- The package sends no mail. Stripe emails the invoice and the receipt.
- Stripe's invoice links expire; do not store them.
- Stripe promotion codes have no start date: a scheduled code is only blocked by the app's own `validate()`. Stripe Checkout's own code field is never offered.
- Discount code validation is not rate limited by the package; the app must throttle the endpoint that calls `validate()`. Codes need enough entropy.
- The package does not store `PaymentAccount` rows on `create()`; the app does.

## Upgrading from 0.3

v0.4.0 removes everything that ran inside the application instead of at Stripe.

- Removed: the local invoice, tax and discount code drivers, PDF rendering and the `spatie/laravel-pdf` dependency, the document routes and views, `CapabilitySource`, `CapabilitySourcesData`, `PaymentProfile`, `isHandledByCheckout()`, `Payments::tax()`, `Payments::refunds()`, credit notes, `PaymentInvoiceIssued`, `ProvidesIssuer`, discount code reservations, and the config sections `routes` and `local`.
- `PaymentContext` only takes `provider` and `providerAccountId`.
- `Payments::invoices()` and `Payments::discounts()` take no arguments.
- `ProvidesInvoices` only has `find()`; `InvoiceData` is `providerInvoiceId`, `number`, `status`, `hostedUrl`, `pdfUrl`.
- `ManagesDiscountCodes::redeem()` is now `syncRedemptions()`; `validate()` no longer takes a reference.
- `CreateCheckoutData::$providerDiscountId` is now `$providerPromotionCodeId`; `CheckoutLineItemData::$taxPercentage` is gone.
- Refunds are made in the Stripe dashboard. Subscribe the snapshot event destination to `charge.refunded` and listen to `PaymentRefunded`.
- Schema: the tables `payment_invoices`, `payment_tax_rates` and `payment_document_sequences` are gone. In `payment_discount_codes` the column `provider_discount_id` is renamed `provider_promotion_code_id`, the columns `source`, `reserved_reference` and `reserved_until` are gone, and the four provider columns are no longer nullable. The package ships only the new create migration, no migration from the 0.3 schema; an app with existing tenant tables has to write that migration itself.

The removed code stays available in the git tag `v0.3.0`.

## Documentation (wiki)

The `docs/` directory holds the full documentation, written to be copied to the GitHub wiki.

- [Home](docs/Home.md)
- [Architecture](docs/Architecture.md)
- [Configuration](docs/Configuration.md)
- [Payment Context](docs/Payment-Context.md)
- [Accounts and Onboarding](docs/Accounts-and-Onboarding.md)
- [Checkout](docs/Checkout.md)
- [Tax](docs/Tax.md)
- [Discount Codes](docs/Discount-Codes.md)
- [Invoices](docs/Invoices.md)
- [Refunds](docs/Refunds.md)
- [Webhooks](docs/Webhooks.md)
- [Data Model](docs/Data-Model.md)
- [Extending](docs/Extending.md)
- [Host App Integration](docs/Host-App-Integration.md)
- [Security and Limitations](docs/Security-and-Limitations.md)
- [Testing](docs/Testing.md)
- [Glossary](docs/Glossary.md)

## Testing

The test suite uses Pest and Orchestra Testbench with an in-memory SQLite database. Stripe is replaced by a fake HTTP client that records every request (`tests/Support/FakeStripe.php`), so no network or keys are needed.

```bash
composer install
composer test
```

GitHub Actions runs the suite on pushes and pull requests that change code (PHP 8.4 and 8.5, Laravel 12 and 13). See [Testing](docs/Testing.md).

## License

MIT. See [LICENSE](LICENSE).
