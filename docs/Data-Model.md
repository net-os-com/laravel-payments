# Data model

[Home](Home.md) › Data Model

The package owns three tables. Two live on the **central** connection, one on the **tenant** connection.

```mermaid
erDiagram
    payment_accounts {
        bigint id PK
        string owner_type
        string owner_id
        string provider
        string provider_account_id
        string status
    }
    payment_webhook_events {
        bigint id PK
        string provider
        string provider_event_id
        string provider_account_id
        string type
        json payload
    }
    payment_discount_codes {
        bigint id PK
        string code
        string type
        tinyint percent_off
        string provider
        string provider_account_id
        string provider_coupon_id
        string provider_promotion_code_id
        int times_redeemed
    }
    payment_accounts ||..o{ payment_webhook_events : "provider_account_id (no FK)"
    payment_accounts ||..o{ payment_discount_codes : "provider_account_id (no FK, other DB)"
```

There are no foreign keys between the package's tables: central and tenant tables can be in different databases, and the owner (`owner_type`, `owner_id`) is the app's model.

## Connections

| Table | Connection config | Model | How the connection is chosen |
| --- | --- | --- | --- |
| `payment_accounts` | `payments.connections.central` | `PaymentAccount` | `getConnectionName()`: config value, else the model default |
| `payment_webhook_events` | `payments.connections.central` | `PaymentWebhookEvent` | same |
| `payment_discount_codes` | `payments.connections.tenant` | `PaymentDiscountCode` | trait `UsesTenantConnection`: config value (`null` = default connection) |

Central migrations call `Schema::connection(config('payments.connections.central'))`; the tenant migration returns `config('payments.connections.tenant')` from `getConnection()`.

## Central tables

### payment_accounts

An account at a payment provider. An owner can have several over time; the one without `deactivated_at` is current.

Migration: `database/migrations/2026_11_04_000001_create_payment_accounts_table.php`

| Column | Type | Null | Purpose |
| --- | --- | --- | --- |
| `id` | bigint, PK | no | |
| `owner_type` | string | no | Morph class of the owner (tenant, team, ...). |
| `owner_id` | string | no | Owner key as string, so UUID and integer keys both fit. |
| `provider` | string | no | `Provider` value, e.g. `stripe`. |
| `provider_account_id` | string | no | e.g. Stripe `acct_...`. |
| `status` | string | no | `PaymentAccountStatus`: `onboarding`, `active`, `restricted`, `deactivated`. |
| `business_name` | string | yes | From the provider (registered name or display name). |
| `email` | string | yes | Contact email at the provider. |
| `capabilities` | json | yes | e.g. `{"payments": "active", "payouts": "pending"}`. |
| `requirements_due` | json | yes | Descriptions of what the holder still has to provide. |
| `configuration` | json | yes | `AccountConfigurationData` at the last sync; `null` until the first sync. |
| `metadata` | json | yes | Free data of the app for this account. The package never writes it; a new account starts empty. |
| `connected_by` | string | yes | Free text set by the app, e.g. the user's name. |
| `synced_at` | timestamp | yes | Last `SyncPaymentAccountAction`. |
| `activated_at` | timestamp | yes | First time the provider reported `active`. |
| `deactivated_at` | timestamp | yes | Set by `DeactivatePaymentAccountAction`, when the app stops using the account or the account holder disconnects it at the provider. |
| `created_at`, `updated_at` | timestamps | yes | |

Indexes: unique `(provider, provider_account_id)`; index `(owner_type, owner_id)`.

Model `NetOS\Payments\Models\PaymentAccount`:

| Member | Description |
| --- | --- |
| `$guarded = ['id']` | Everything else is mass assignable. |
| casts | `provider` → `Provider`, `status` → `PaymentAccountStatus`, `capabilities`, `requirements_due` and `metadata` → array, `configuration` → `AccountConfigurationData`, timestamps → datetime |
| `owner(): MorphTo` | The app model that owns the account. |
| `scopeForOwner(Builder, Model $owner)` | `owner_type = $owner->getMorphClass()` and `owner_id = (string) $owner->getKey()` |
| `scopeCurrent(Builder)` | `deactivated_at` is null |

### payment_webhook_events

The inbox of verified provider events.

Migration: `database/migrations/2026_11_04_000002_create_payment_webhook_events_table.php`

| Column | Type | Null | Purpose |
| --- | --- | --- | --- |
| `id` | bigint, PK | no | Passed to `ProcessWebhookEventJob`. |
| `provider` | string | no | |
| `provider_event_id` | string | no | e.g. `evt_...`. |
| `provider_account_id` | string | yes | Connected account; `null` for platform events (skipped). |
| `type` | string | no | Event type. |
| `payload` | json | no | Full decoded body. May contain customer personal data. |
| `attempts` | unsigned int, default 0 | no | Incremented at the start of each processing run. |
| `exception` | text | yes | Last exception as string (with trace). |
| `processed_at` | timestamp | yes | Set on success; processed rows are never processed again. |
| `failed_at` | timestamp | yes | Last failure; cleared on success. |
| `created_at`, `updated_at` | timestamps | yes | |

Index: unique `(provider, provider_event_id)` (deduplication).

Model `PaymentWebhookEvent`: `$guarded = ['id']`; casts `provider` → `Provider`, `payload` → array, `processed_at`/`failed_at` → datetime.

## Tenant table

### payment_discount_codes

The mirror of a discount code at the provider: for Stripe, a coupon with its promotion code. The mirror keeps what Stripe has no field for: the description and the start date.

Migrations: `database/migrations/tenant/2026_11_05_000001_create_payment_discount_codes_table.php` and `2026_12_28_000001_add_source_to_payment_discount_codes_table.php`

| Column | Type | Null | Purpose |
| --- | --- | --- | --- |
| `id` | bigint, PK | no | |
| `name` | string | no | Internal name. |
| `description` | string | yes | |
| `code` | string, indexed | no | Upper case. Not unique: Stripe accepts a code again once the earlier one is inactive. |
| `type` | string | no | `DiscountCodeType`: `one_time`, `long_term`. |
| `percent_off` | unsigned tinyint | no | |
| `valid_from` | date | no | Inclusive start. |
| `valid_until` | date | yes | Inclusive end; `null` = none. |
| `provider` | string | no | `Provider` value, e.g. `stripe`. |
| `provider_account_id` | string | no | Account the coupon and promotion code live on. |
| `provider_coupon_id` | string | no | Stripe coupon id. |
| `provider_promotion_code_id` | string | no | Stripe promotion code id (`promo_...`); passed to Checkout. **Unique** together with `provider_account_id`. |
| `source` | string | no | `DiscountCodeSource`: `app` (default) or `provider`, for codes created at the provider. |
| `times_redeemed` | unsigned int, default 0 | no | A copy of Stripe's count, updated by `syncRedemptions()` and `setActive()`. |
| `created_by` | unsigned bigint | yes | App user id. |
| `deactivated_at` | timestamp | yes | Set by `setActive(false)`. |
| `deactivated_by` | unsigned bigint | yes | App user id. |
| `deleted_at` | timestamp | yes | Deleted at the provider. Not a soft delete: the row stays visible. |
| `created_at`, `updated_at` | timestamps | yes | |

Model `PaymentDiscountCode`:

| Member | Description |
| --- | --- |
| `$fillable` | all columns above except `id` and timestamps |
| casts | `type` → `DiscountCodeType`, `provider` → `Provider`, `valid_from`/`valid_until` → `immutable_date`, `deactivated_at`/`created_at` → `immutable_datetime`, `percent_off` and `times_redeemed` → integer |
| `scopeWhereStatusIn(Builder, list<DiscountCodeStatus> $statuses)` | the rows whose computed `status` is one of these |
| `scopeWhereCode(Builder, string $code)` | `code = mb_strtoupper(mb_trim($code))` |
| `status` attribute | Computed `DiscountCodeStatus`; see [Discount Codes](Discount-Codes.md#statuses-and-reasons). |

## Money

All amounts are integers in minor units (cents). Totals include tax.

## What the package does not store

- Checkouts and payments: the app keeps its own records, with at least the provider's account, checkout, payment, invoice and customer ids.
- Refunds: reported by `PaymentRefunded`, stored by the app.
- Invoices: created and kept by Stripe, read on demand with `find()`.
- Tax rates: Stripe Tax calculates the tax.
