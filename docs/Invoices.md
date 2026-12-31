# Invoices

[Home](Home.md) › Invoices

Stripe creates, numbers, renders and emails the invoice as part of a paid checkout. The package only reads it.

## Contract

```php
interface ProvidesInvoices
{
    public function find(PaymentContext $context, string $providerInvoiceId): InvoiceData;
}
```

`Payments::invoices()` returns the driver named in `config('payments.drivers.invoices')` (default `stripe`, `StripeInvoiceDriver`).

## How the invoice is created

`StripeCheckoutDriver` turns on `invoice_creation` in every Checkout Session. The invoice is created on the connected account with:

- `description` (`CreateCheckoutData::$description`), `footer` (`CreateCheckoutData::$invoiceFooter`) and `metadata`;
- `rendering_options.amount_tax_display`: `include_inclusive_tax`, or `exclude_tax` for prices without tax;
- the Stripe customer, billing address and tax id from Checkout.

After payment, `ProviderCheckoutData::$providerInvoiceId` holds the invoice id (`in_...`). Store it with the app's payment record.

The account holder's Stripe email settings decide whether Stripe emails the invoice. The package sends no mail and dispatches no event for an invoice.

## Reading an invoice

```php
$invoice = Payments::invoices()->find($context, $payment->provider_invoice_id);
```

`find()` retrieves the invoice from the connected account (`$context->requireAccount()`), so the context must carry the account the payment was made on.

### InvoiceData

| Property | Type | Stripe source |
| --- | --- | --- |
| `providerInvoiceId` | `string` | `invoice.id` |
| `number` | `?string` | `invoice.number`; `null` until the invoice is finalized |
| `status` | `string` | see below |
| `hostedUrl` | `?string` | `hosted_invoice_url`, a page where the customer views the invoice |
| `pdfUrl` | `?string` | `invoice_pdf` |

Stripe finalizes the invoice shortly after the payment, so `number`, `hostedUrl` and `pdfUrl` can be `null` on the first `find()`. Call it again later.

### Status

| Condition (first match) | `status` |
| --- | --- |
| `post_payment_credit_notes_amount` is above 0 and at least the invoice `total` | `credited` |
| `post_payment_credit_notes_amount` is above 0 | `partially_credited` |
| otherwise | Stripe's own status (`draft`, `open`, `paid`, ...) |

Stripe keeps a credited invoice `paid`; the driver derives the two credited statuses from the credit notes on the invoice. The package creates no credit notes. They appear when the account holder refunds on the invoice in the Stripe dashboard. See [Refunds](Refunds.md).

## Links expire

Stripe's `hostedUrl` and `pdfUrl` stop working after a while. Do not store them. Store `providerInvoiceId` and call `find()` when the app shows the invoice or sends a link, so the customer always gets a fresh one. `number` and `status` are safe to store, but `status` changes after a refund on the invoice.
