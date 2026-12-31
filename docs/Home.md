# Laravel Payments wiki

`net-os/laravel-payments` is a driver-based layer for payments in multi-tenant Laravel apps: connected accounts, checkouts, invoices and discount codes, plus a webhook pipeline. Everything runs through Stripe; the driver seams are kept so another provider or an implementation inside the app can be plugged in later. Net OS is the reference host app.

> [!NOTE]
> Version 0.x: until 1.0 the API, config and schema may change between minor versions. The tests run against a fake of Stripe's API. Read [Security and Limitations](Security-and-Limitations.md) before going to production.

## Pages

| Page | What it covers |
| --- | --- |
| [Architecture](Architecture.md) | Layers, the `Payments` entry point, one manager per capability, how a driver is picked, diagrams. |
| [Configuration](Configuration.md) | Every config key, env var and default; connections; the service provider; migrations. |
| [Payment Context](Payment-Context.md) | `PaymentContext` and who builds it. |
| [Accounts and Onboarding](Accounts-and-Onboarding.md) | Stripe Connect Accounts v2, account links, refresh and return, defaults and branding, account status and sync. |
| [Checkout](Checkout.md) | `CreateCheckoutData`, line items, what every session contains, returning customers, expiry, statuses. |
| [Tax](Tax.md) | Stripe Tax inside Checkout, prices with or without tax, the account's tax status. |
| [Discount Codes](Discount-Codes.md) | Coupons and promotion codes, the mirror table, validation, statuses, syncing redemptions. |
| [Invoices](Invoices.md) | Invoices created by Stripe in Checkout, reading one with `find()`, expiring links. |
| [Refunds](Refunds.md) | Refunds made in the Stripe dashboard and the `PaymentRefunded` event. |
| [Webhooks](Webhooks.md) | Route, signature verification, storage, job, events, Stripe event destinations, Stripe CLI. |
| [Data Model](Data-Model.md) | Every table and column, central vs tenant, models and casts. |
| [Extending](Extending.md) | Replacing a driver, adding a provider, bringing a capability back into the app. |
| [Host App Integration](Host-App-Integration.md) | What the app must build. |
| [Security and Limitations](Security-and-Limitations.md) | Security notes and known limitations, with file references. |
| [Testing](Testing.md) | The Pest suite, the fake Stripe API, running the tests and CI. |
| [Glossary](Glossary.md) | Terms used in the code and these pages. |

## In one picture

```mermaid
flowchart LR
    App[Host app] -->|PaymentContext| Facade[Payments facade]
    Facade --> AM[AccountManager]
    Facade --> CM[CheckoutManager]
    Facade --> IM[InvoiceManager]
    Facade --> DM[DiscountCodeManager]
    Facade --> WM[WebhookManager]
    AM --> SA[StripeAccountDriver]
    CM --> SC[StripeCheckoutDriver]
    IM --> SI[StripeInvoiceDriver]
    DM --> SD[StripeDiscountCodeDriver]
    WM --> SW[StripeWebhookDriver]
    SA & SC & SI & SD --> Stripe[(Stripe API)]
    SD --> DB[(payment_discount_codes)]
    Stripe -->|webhooks| SW
```

## Where to start

1. Install and configure: [Configuration](Configuration.md).
2. Implement `ResolvesPaymentContext`: [Host App Integration](Host-App-Integration.md).
3. Connect an account: [Accounts and Onboarding](Accounts-and-Onboarding.md).
4. Take a payment: [Checkout](Checkout.md), then [Webhooks](Webhooks.md).
