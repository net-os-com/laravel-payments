# Extending

[Home](Home.md) › Extending

The package ships Stripe drivers only. Every capability is still an `Illuminate\Support\Manager` behind a contract, so a driver can be replaced, another provider can be added, and a capability can be brought back into the application. This page says how, and where the seams end.

## What is a seam and what is not

| Capability | Contract | Driver chosen by | Replace from the app with |
| --- | --- | --- | --- |
| Accounts | `ManagesAccounts` | `$context->provider` | `AccountManager::extend('stripe', ...)` |
| Checkouts | `ProcessesCheckouts` | `$context->provider` | `CheckoutManager::extend('stripe', ...)` |
| Webhooks | `TranslatesWebhooks` | the `{provider}` route segment | `WebhookManager::extend('stripe', ...)` |
| Invoices | `ProvidesInvoices` | `config('payments.drivers.invoices')` | `InvoiceManager::extend($name, ...)` + config |
| Discount codes | `ManagesDiscountCodes` | `config('payments.drivers.discount_codes')` | `DiscountCodeManager::extend($name, ...)` + config |
| Tax | none | not a driver | a replacement checkout driver |
| Refunds | none | not a driver | own code in the app, or a webhook driver that reports them |

Two limits to know before starting:

- **`Provider` is an enum inside the package** with one case, `STRIPE`. `PaymentContext`, `PaymentAccount`, `PaymentDiscountCode`, `PaymentWebhookEvent` and the webhook route all use it. A second provider needs a new case, which is a change to the package (enums cannot be extended from the app).
- **Tax has no contract.** `StripeCheckoutDriver` always sets `automatic_tax` and `invoice_creation`. Any implementation that takes tax or invoicing away from Stripe also needs another checkout driver.

## Rules for drivers

- **Stateless.** A driver instance is cached by its manager and reused for every merchant in the process. Take everything merchant-specific from the `PaymentContext` argument. Constructor arguments may only hold process-wide things (clients, config).
- **Account calls through `requireAccount()`.** It throws `AccountNotConnectedException` when no account is connected.
- **Return the package's DTOs** (`ProviderCheckoutData`, `InvoiceData`, ...), with amounts in minor units including tax.
- **Do not catch provider exceptions** unless you can handle them; the host app decides how to present them.

## Registering a driver

The service provider binds the five managers as container singletons, and `Payments` receives those same instances. Register a driver from your service provider's `boot()`:

```php
use NetOS\Payments\Managers\InvoiceManager;

public function boot(): void
{
    $this->app->make(InvoiceManager::class)->extend('archive', fn ($app) => new ArchiveInvoiceDriver(
        $app->make(StripeClient::class),
    ));
}
```

Then name it:

```dotenv
PAYMENTS_INVOICE_DRIVER=archive
```

- A driver registered with `extend()` wins over the package's `create{Name}Driver()` method of the same name, so `extend('stripe', ...)` replaces a Stripe driver.
- A manager caches a driver once it is created, and `extend()` does not clear that cache. Register the driver before the name is first used, for example in `boot()`.
- For accounts, checkouts and webhooks there is no config key: the name is always the provider's value.

## Invoices in the application

Goal: the app issues its own invoices instead of Stripe.

1. **Implement `ProvidesInvoices`.** The contract has one method:

   ```php
   class LocalInvoiceDriver implements ProvidesInvoices
   {
       public function find(PaymentContext $context, string $providerInvoiceId): InvoiceData
       {
           $invoice = Invoice::query()->findOrFail($providerInvoiceId);

           return new InvoiceData(
               providerInvoiceId: (string) $invoice->id,
               number: $invoice->number,
               status: $invoice->status,
               hostedUrl: route('invoices.show', $invoice),
               pdfUrl: route('invoices.pdf', $invoice),
           );
       }
   }
   ```

2. **Register and name it**: `InvoiceManager::extend('local', ...)` and `PAYMENTS_INVOICE_DRIVER=local`.
3. **Build everything the contract does not cover in the app**: the table, numbering, rendering, hosting and mailing of the invoice, and issuing it after a paid checkout (in the listener of `PaymentCheckoutUpdated`). The contract only reads; it has no method to issue an invoice or a credit note.
4. **Stop Stripe from invoicing too.** `StripeCheckoutDriver` always turns on `invoice_creation`, so Stripe would still create and email its own invoice. Replace the checkout driver (see [Tax in the application](#tax-in-the-application)).

## Discount codes in the application

Goal: codes that exist only in the app's database.

1. **Implement `ManagesDiscountCodes`** (`create`, `setActive`, `validate`, `syncRedemptions`, `list`), register it with `DiscountCodeManager::extend('local', ...)` and set `PAYMENTS_DISCOUNT_CODE_DRIVER=local`.
2. **Storage.** The contract returns `PaymentDiscountCode` models. In `payment_discount_codes` the columns `provider`, `provider_account_id`, `provider_coupon_id` and `provider_promotion_code_id` are not nullable, and `provider` is cast to the `Provider` enum. A driver without a provider has to fill them with values of its own, or the app adds a migration that makes them nullable.
3. **Counting use.** Stripe no longer counts. `syncRedemptions()` becomes the place where the driver increments `times_redeemed` after a paid checkout. Guarding a one-time code against two open checkouts at once is the driver's job.
4. **Applying the discount.** `CreateCheckoutData::$providerPromotionCodeId` is the only discount input of the checkout, and it means a Stripe promotion code. For a code Stripe does not know, pass `null` and lower the line amounts in the app before creating the checkout. Stripe then reports no discount, and its invoice shows the lowered prices.

## Tax in the application

Tax is the one capability without a seam. To calculate tax in the app:

1. **Write a checkout driver** that implements `ProcessesCheckouts` and builds the session without `automatic_tax`, for example with a Stripe tax rate per line item.
2. **Register it over the Stripe one**: `CheckoutManager::extend('stripe', ...)`.
3. **Get the rate to the driver.** `CheckoutLineItemData` has `description`, `unitAmount` and `quantity`, and no tax field. The driver has to derive the rate from something else it receives (for example `CreateCheckoutData::$metadata`), or the DTO has to change in the package.

The amounts the package passes around stay tax-inclusive either way.

## Refunds from the application

The package has no refund call. An app that wants one calls the provider itself, for Stripe with the container's client:

```php
app(StripeClient::class)->refunds->create(
    ['payment_intent' => $providerPaymentId],
    ['stripe_account' => $context->requireAccount()],
);
```

Stripe then sends `charge.refunded`, and the app hears about the result through `PaymentRefunded` like any other refund. See [Refunds](Refunds.md).

## Adding a provider (PSP)

To add, say, a provider `acme`:

1. **Enum:** add `case ACME = 'acme';` to `NetOS\Payments\Enums\Provider`. This is a change to the package.
2. **Drivers:** implement the contracts that follow the provider:

   | Contract | Required for |
   | --- | --- |
   | `ManagesAccounts` | onboarding merchants |
   | `ProcessesCheckouts` | taking payments, including tax and the invoice |
   | `TranslatesWebhooks` | the webhook route `/payments/webhooks/acme` |

3. **Managers:** add `createAcmeDriver()` to `AccountManager`, `CheckoutManager` and `WebhookManager`, or `extend('acme', ...)` them from the app.
4. **Invoices and discount codes:** these two follow config, not the provider. `config('payments.drivers')` names one driver for the whole application. With merchants on two providers at the same time, the driver named there has to look at `$context->provider` and hand over to the right implementation itself.
5. **Webhooks:** `translate()` must verify the signature and throw `UnexpectedValueException` (or Stripe's `SignatureVerificationException`) for bad requests, including a body that cannot be decoded, because only those map to `400` in `WebhookController`. `checkoutId()`, `refundedPayment()`, `isAccountDisconnected()` and `isAccountEvent()` decide what `ProcessWebhookEventJob` does: dispatch `PaymentCheckoutUpdated`, dispatch `PaymentRefunded`, deactivate the account, or sync it.
6. **Config:** add a provider section to `config/payments.php` and read it in the `create...Driver()` methods.

```mermaid
flowchart LR
    P[Provider::ACME] --> AM[AccountManager::createAcmeDriver]
    P --> CM[CheckoutManager::createAcmeDriver]
    P --> WM[WebhookManager::createAcmeDriver]
    AM --> AD[AcmeAccountDriver implements ManagesAccounts]
    CM --> CD[AcmeCheckoutDriver implements ProcessesCheckouts]
    WM --> WD[AcmeWebhookDriver implements TranslatesWebhooks]
    C["config('payments.drivers')"] --> IM[InvoiceManager]
    C --> DM[DiscountCodeManager]
```

A checkout without a provider (for example a manual bank transfer) is also a new `Provider` case with its own drivers.

## The v0.3.0 implementations as reference

Up to v0.3.0 the package had its own drivers for invoices, tax and discount codes. They were removed in v0.4.0 and remain in the git tag `v0.3.0`:

| Subject | Files in `v0.3.0` |
| --- | --- |
| Invoices, credit notes | `src/Drivers/Local/LocalInvoiceDriver.php`, `src/Support/DocumentNumberer.php`, `src/Support/LocalDocumentPresenter.php`, `src/Jobs/RenderInvoicePdfJob.php`, `routes/documents.php` |
| Tax | `src/Drivers/Local/LocalTaxDriver.php`, `src/Drivers/Stripe/StripeTaxRates.php`, `src/Models/PaymentTaxRate.php` |
| Discount codes | `src/Drivers/Local/LocalDiscountCodeDriver.php` |
| Refunds through the API | `src/Drivers/Stripe/StripeRefundDriver.php` |
| Schema | `database/migrations/tenant/` |

```bash
git show v0.3.0:src/Drivers/Local/LocalInvoiceDriver.php
```

They were written against the v0.3.0 contracts, which were wider than today's (`issue()`, `creditNote()`, `reserve()`, a tax contract, capability sources on the context). Use them as a starting point for the app's own code, not as drop-in drivers.

## Testing drivers

The package's own suite is described in [Testing](Testing.md). Practical options for a new driver:

- Reuse the suite's `FakeStripe` approach: register a recording fake with `Stripe\ApiRequestor::setHttpClient()` so the real Stripe client talks to it.
- Bind your own `Stripe\StripeClient` in the container (for example pointed at `stripe-mock`) before the managers create drivers.
- Construct drivers directly with fakes; all their dependencies are constructor arguments.
- Build contexts with `new PaymentContext(Provider::STRIPE, 'acct_test')`.
