# Configuration

[Home](Home.md) › Configuration

## Service provider

`NetOS\Payments\PaymentsServiceProvider` is auto-discovered.

| Phase | What it does |
| --- | --- |
| `register()` | `mergeConfigFrom(config/payments.php, 'payments')`; singletons for the five managers (`AccountManager`, `CheckoutManager`, `InvoiceManager`, `DiscountCodeManager`, `WebhookManager`); singleton `NetOS\Payments\Payments`; singleton `Stripe\StripeClient` with `['api_key' => config('payments.stripe.secret') ?: null]`. |
| `boot()` | `loadMigrationsFrom(database/migrations)` (central only); `loadRoutesFrom(routes/webhooks.php)`; `publishes([config/payments.php => config_path('payments.php')], 'payments-config')`; `publishes([database/migrations => database_path('migrations')], 'payments-migrations')`; in the console, `commands([RetryWebhookEventsCommand::class])`. |

The facade alias `Payments` points at `NetOS\Payments\Facades\Payments`.

Because `StripeClient` is a container singleton, a test or a host app can replace it with its own binding (for example a client pointed at `stripe-mock`). Because the managers are singletons too, a driver registered with `extend()` on a manager is the one the facade uses (see [Extending](Extending.md)).

## Config keys

```php
return [
    'connections' => [
        'central' => env('PAYMENTS_CENTRAL_CONNECTION'),
        'tenant' => env('PAYMENTS_TENANT_CONNECTION'),
    ],
    'drivers' => [
        'invoices' => env('PAYMENTS_INVOICE_DRIVER', 'stripe'),
        'discount_codes' => env('PAYMENTS_DISCOUNT_CODE_DRIVER', 'stripe'),
    ],
    'queue' => env('PAYMENTS_QUEUE', 'payments'),
    'webhook_path' => 'payments/webhooks',
    'stripe' => [
        'secret' => env('STRIPE_SECRET'),
        'webhook_secrets' => [
            'snapshot' => env('STRIPE_WEBHOOK_SECRET'),
            'thin' => env('STRIPE_THIN_WEBHOOK_SECRET'),
        ],
        'country' => env('STRIPE_ACCOUNT_COUNTRY', 'nl'),
        'currency' => env('STRIPE_ACCOUNT_CURRENCY', 'eur'),
    ],
];
```

| Key | Env var | Default | Read by | Notes |
| --- | --- | --- | --- | --- |
| `connections.central` | `PAYMENTS_CENTRAL_CONNECTION` | `null` | `PaymentAccount`, `PaymentWebhookEvent`, central migrations | `null` falls back to the model's default connection. In a stancl/tenancy app set it to the central connection name, otherwise the models follow the tenant connection while tenancy is initialized. |
| `connections.tenant` | `PAYMENTS_TENANT_CONNECTION` | `null` | `PaymentDiscountCode` (`UsesTenantConnection`), the tenant migration (`getConnection()`) | `null` means the default connection, which stancl/tenancy switches to the tenant database. |
| `drivers.invoices` | `PAYMENTS_INVOICE_DRIVER` | `stripe` | `InvoiceManager::getDefaultDriver()` | The driver `Payments::invoices()` returns. Only `stripe` ships; another name must be registered with `extend()` first. |
| `drivers.discount_codes` | `PAYMENTS_DISCOUNT_CODE_DRIVER` | `stripe` | `DiscountCodeManager::getDefaultDriver()` | The driver `Payments::discounts()` returns. Same rule. |
| `queue` | `PAYMENTS_QUEUE` | `payments` | `ProcessWebhookEventJob` constructor (`onQueue`) | A worker must listen to this queue. |
| `webhook_path` | none | `payments/webhooks` | `routes/webhooks.php` | Route: `POST {webhook_path}/{provider}`, name `payments.webhooks`. Not an env var; publish the config to change it. |
| `stripe.secret` | `STRIPE_SECRET` | `null` | `StripeClient` singleton | Platform account secret key. `StripeAccountDriver::dashboardUrl()` checks whether it starts with `sk_test_` or `rk_test_`. |
| `stripe.webhook_secrets.snapshot` | `STRIPE_WEBHOOK_SECRET` | `null` | `StripeWebhookDriver` | Verifies non-thin events. |
| `stripe.webhook_secrets.thin` | `STRIPE_THIN_WEBHOOK_SECRET` | `null` | `StripeWebhookDriver` | Verifies events whose JSON has `"object": "v2.core.event"`. |
| `stripe.country` | `STRIPE_ACCOUNT_COUNTRY` | `nl` | `StripeAccountDriver` (`identity.country`) | One country for all new accounts. |
| `stripe.currency` | `STRIPE_ACCOUNT_CURRENCY` | `eur` | `StripeAccountDriver` (`defaults.currency`) | Checkout currency comes from `CreateCheckoutData::$currency`, not from here. |

The accounts, checkouts and webhooks drivers are not in `drivers`: they follow the provider of the payment context (or of the webhook route).

## Environment example

```dotenv
STRIPE_SECRET=
STRIPE_WEBHOOK_SECRET=
STRIPE_THIN_WEBHOOK_SECRET=
STRIPE_ACCOUNT_COUNTRY=nl
STRIPE_ACCOUNT_CURRENCY=eur
PAYMENTS_CENTRAL_CONNECTION=mysql
PAYMENTS_TENANT_CONNECTION=
PAYMENTS_QUEUE=payments
```

## Connections in practice

| App type | `central` | `tenant` |
| --- | --- | --- |
| Single database | `null` | `null` |
| stancl/tenancy, database per tenant | the central connection (e.g. `mysql`) | `null` (the tenant connection tenancy sets as default) |
| Separate payments database | its connection name | its connection name |

## Migrations

| Path | Loaded by the package | Contents |
| --- | --- | --- |
| `database/migrations` | Yes, `loadMigrationsFrom()` | `payment_accounts`, `payment_webhook_events` on `connections.central` (via `Schema::connection(...)`) |
| `database/migrations/tenant` | **No** | `payment_discount_codes` on `connections.tenant` (via the migration's `getConnection()`) |

`loadMigrationsFrom()` does not descend into subdirectories, so the tenant path must be registered by the app.

Both groups can also be published:

```bash
php artisan vendor:publish --tag=payments-migrations
```

This copies `database/migrations`, including the `tenant` subdirectory, to the app's `database/migrations`, so the tenant migration lands in `database/migrations/tenant`. Then register only that app path for tenant migrations instead of the vendor path below.

**stancl/tenancy:**

```php
// config/tenancy.php
'migration_parameters' => [
    '--force' => true,
    '--path' => [
        database_path('migrations/tenant'),
        base_path('vendor/net-os/laravel-payments/database/migrations/tenant'),
    ],
    '--realpath' => true,
],
```

**Single database:** call `$this->loadMigrationsFrom(base_path('vendor/net-os/laravel-payments/database/migrations/tenant'))` from a service provider, or pass `--path` to `migrate`.

The package ships only create migrations. It has no migration from the v0.3 schema (see the README's upgrade notes).

## Queue

Webhook processing runs in `ProcessWebhookEventJob` on `payments.queue`, with `$tries = 5` and `$backoff = [10, 60, 300, 900]`; it sets no timeout of its own. `php artisan payments:retry-webhooks` queues stored events that are still unprocessed. See [Webhooks](Webhooks.md#operations).
