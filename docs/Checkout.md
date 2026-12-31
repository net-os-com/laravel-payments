# Checkout

[Home](Home.md) › Checkout

A checkout is a hosted payment page on the merchant's account. With Stripe it is a **Stripe Checkout Session** created as a **direct charge** on the connected account. Stripe calculates the tax, applies the discount code and creates and emails the invoice inside it.

## Contract

```php
interface ProcessesCheckouts
{
    public function create(PaymentContext $context, CreateCheckoutData $data): ProviderCheckoutData;
    public function fetch(PaymentContext $context, string $providerCheckoutId): ProviderCheckoutData;
    public function expire(PaymentContext $context, string $providerCheckoutId): ProviderCheckoutData;
}
```

Implemented by `StripeCheckoutDriver`. All three methods call `$context->requireAccount()` and send `['stripe_account' => $accountId]`.

## CreateCheckoutData

| Property | Type | Required | Notes |
| --- | --- | --- | --- |
| `lineItems` | `array<CheckoutLineItemData>` | yes | See below. |
| `currency` | `string` | yes | ISO code, lower case for Stripe (e.g. `eur`). Applied to every line. |
| `customerEmail` | `string` | yes | Prefills Checkout for a new customer and is the receipt address. |
| `successUrl` | `string` | yes | Stripe `success_url`. |
| `cancelUrl` | `string` | yes | Stripe `cancel_url`. |
| `expiresAt` | `CarbonImmutable` | yes | Stripe `expires_at`. Must be 30 minutes to 24 hours from now, as Stripe requires; otherwise `create()` throws `InvalidArgumentException` before calling Stripe. |
| `providerPromotionCodeId` | `?string` | yes (nullable) | A Stripe promotion code id (`promo_...`) to apply. Pass only a code the app validated first. |
| `description` | `string` | yes | PaymentIntent description and invoice description. |
| `invoiceFooter` | `?string` | no | Footer of the Stripe invoice. |
| `metadata` | `array<string, string>` | no | Copied to the session, the PaymentIntent and the Stripe invoice. |
| `providerCustomerId` | `?string` | no | A returning customer at the provider (`cus_...`). `null` creates a new customer from the email. |
| `buttonColor` | `?string` | no | Hex color of the pay button, sent as `branding_settings.button_color`. Stripe Checkout ignores the primary color of the account's branding. `null` leaves the button to that branding. Stripe documents no automatic text color, so pass a color with enough contrast with white. |
| `taxBehavior` | `TaxBehavior` | no | `INCLUSIVE` (default) or `EXCLUSIVE`: whether the line amounts contain the tax or Stripe adds it. See [Tax](Tax.md). |
| `paymentMethods` | `?list<string>` | no | Stripe names, e.g. `['card', 'ideal']`, sent as `allowed_payment_method_types`. `null` offers every method that is on for the account. Google Pay and Apple Pay come with `card`. Stripe leaves out a method the account can not use, and refuses the checkout when none is left. |

### CheckoutLineItemData

| Property | Type | Default | Notes |
| --- | --- | --- | --- |
| `description` | `string` | | Stripe `product_data.name`. |
| `unitAmount` | `int` | | Minor units, including or excluding tax as set by `taxBehavior`. |
| `quantity` | `int` | `1` | |

## What every session contains

```php
$params = [
    'mode' => 'payment',
    'line_items' => [...],            // price_data with currency, unit_amount, tax_behavior
    'payment_intent_data' => ['description' => ..., 'metadata' => ..., 'receipt_email' => ...],
    'success_url' => ..., 'cancel_url' => ..., 'expires_at' => ..., 'metadata' => ...,
    'billing_address_collection' => 'required',
    'tax_id_collection' => ['enabled' => true],
    'automatic_tax' => ['enabled' => true],
    'invoice_creation' => [
        'enabled' => true,
        'invoice_data' => [
            'description' => ..., 'footer' => ..., 'metadata' => ...,
            'rendering_options' => ['amount_tax_display' => ...],
        ],
    ],
];
```

| Part | Effect |
| --- | --- |
| `tax_behavior` on every price | Whether the amounts include tax. See [Tax](Tax.md). |
| `automatic_tax` | Stripe Tax calculates the tax from the customer's details. |
| `billing_address_collection`, `tax_id_collection` | The customer always enters a billing address and can enter a tax id. Returned as `ProviderCheckoutData::$customer`. |
| `invoice_creation` | Stripe creates, numbers and emails the invoice. Empty values of `invoice_data` are filtered out. See [Invoices](Invoices.md). |
| `payment_intent_data.receipt_email` | Always `customerEmail`. Stripe then sends a receipt even when the account holder turned off receipt emails in their dashboard. |

### New or returning customer

| `providerCustomerId` | Added to the session |
| --- | --- |
| `null` | `customer_email: customerEmail` and `customer_creation: always`. Stripe creates a customer on the connected account. |
| given | `customer: providerCustomerId` and `customer_update: { name: auto, address: auto }`, so the billing details the customer enters are saved on the existing customer. Stripe Tax and the tax id field need that. |

`ProviderCheckoutData::$providerCustomerId` returns the customer of a session. Store it to pass it to that customer's next checkout. A customer exists on one connected account, so only reuse the id on the account it came from.

### Discount code

When `providerPromotionCodeId` is given, the session gets `discounts: [{ promotion_code: providerPromotionCodeId }]`. Without one there is no discount. Stripe's own code field (`allow_promotion_codes`) is never offered: Stripe promotion codes have no start date, so that field would accept codes that are not valid yet. See [Discount Codes](Discount-Codes.md#valid_from-handling).

## Using it

```php
$context = app(ResolvesPaymentContext::class)->current();

$checkout = Payments::checkouts($context)->create($context, new CreateCheckoutData(
    lineItems: [new CheckoutLineItemData('Desk', $amount)],
    currency: 'eur',
    customerEmail: $email,
    successUrl: $successUrl,
    cancelUrl: $cancelUrl,
    expiresAt: CarbonImmutable::now()->addMinutes(31),
    providerPromotionCodeId: $code?->provider_promotion_code_id,
    description: 'Desk booking',
    providerCustomerId: $knownProviderCustomerId,   // null for a new customer
));

$payment->update(['provider_checkout_id' => $checkout->providerCheckoutId]);

return redirect()->away($checkout->url);
```

Send full prices: Stripe subtracts the discount and works out the tax. Stripe API errors (`Stripe\Exception\ApiErrorException`) are not caught by the package; catch them in the app. Before calling Stripe, `create()` throws `InvalidArgumentException` when `expiresAt` is not 30 minutes to 24 hours ahead.

## ProviderCheckoutData

Returned by `create()`, `fetch()` and `expire()`.

| Property | Type | Stripe source |
| --- | --- | --- |
| `providerCheckoutId` | `string` | `session.id` (`cs_...`) |
| `url` | `?string` | `session.url` (null once complete or expired) |
| `status` | `CheckoutStatus` | see below |
| `amountTotal` | `?int` | `amount_total`, minor units after discounts |
| `amountDiscount` | `?int` | `total_details.amount_discount` |
| `amountTax` | `?int` | `total_details.amount_tax` |
| `providerPaymentId` | `?string` | `payment_intent` id (`pi_...`); `PaymentRefunded` refers to the payment by this id |
| `providerInvoiceId` | `?string` | `invoice` id (`in_...`) |
| `customerName` | `?string` | `customer_details.name` |
| `metadata` | `array<string, string>` | `session.metadata` |
| `customer` | `?CustomerDetailsData` | `customer_details`; `null` while the session has none |
| `providerCustomerId` | `?string` | `customer` id (`cus_...`) |

### CustomerDetailsData

The billing details the customer entered in Checkout.

| Property | Stripe field |
| --- | --- |
| `name` | `customer_details.name` |
| `email` | `customer_details.email` |
| `companyName` | `customer_details.business_name` |
| `addressLine1`, `addressLine2` | `customer_details.address.line1`, `line2` |
| `postalCode`, `city` | `customer_details.address.postal_code`, `city` |
| `country` | `customer_details.address.country` (ISO 3166-1 alpha-2) |
| `taxIdType`, `taxIdValue` | the first of `customer_details.tax_ids` (`type`, e.g. `eu_vat`, and `value`) |

### Status mapping

| Condition (first match) | `CheckoutStatus` |
| --- | --- |
| `payment_status` is `paid` or `no_payment_required` | `PAID` (`paid`) |
| `status` is `expired` | `EXPIRED` (`expired`) |
| otherwise | `OPEN` (`open`) |

A session that is `complete` but still `unpaid` (an asynchronous payment method that has not settled) maps to `OPEN`. The `checkout.session.async_payment_succeeded` webhook then triggers another fetch.

## fetch and expire

```php
$checkout = Payments::checkouts($context)->fetch($context, $checkoutId);
$checkout = Payments::checkouts($context)->expire($context, $checkoutId);
```

`expire()` calls Stripe's expire endpoint so the customer can no longer pay. Stripe refuses to expire a session that is already complete; the exception reaches the app. A common pattern is: fetch, and only expire when still `OPEN`. If the customer paid in the meantime, the returned status is `PAID`.

## End to end

```mermaid
sequenceDiagram
    autonumber
    actor Customer
    participant App as Host app
    participant Pkg as Payments facade
    participant Stripe
    participant Job as ProcessWebhookEventJob

    Customer->>App: book and pay
    App->>Pkg: discounts()->validate(ctx, code)
    App->>Pkg: checkouts(ctx)->create(ctx, data)
    Pkg->>Stripe: POST checkout/sessions (Stripe-Account)
    Stripe-->>App: url
    App-->>Customer: redirect
    Customer->>Stripe: pays
    par webhook
        Stripe->>Job: checkout.session.completed (via WebhookController)
        Job->>App: PaymentCheckoutUpdated
    and success page
        Stripe-->>Customer: redirect to successUrl
        Customer->>App: GET success page
    end
    App->>Pkg: checkouts(ctx)->fetch(ctx, id)
    Pkg-->>App: status PAID, amounts, providerPaymentId, providerInvoiceId, providerCustomerId
    App->>App: mark paid (idempotent, row lock)
    App->>Pkg: discounts()->syncRedemptions(ctx, code)
    App->>Pkg: invoices()->find(ctx, providerInvoiceId)
```

The webhook and the success page can arrive in any order and both should run the same idempotent sync: lock the app's payment row and only act while it is still pending.

## Expiry and holds

The package checks that `expiresAt` is within Stripe's window (30 minutes to 24 hours from now) and passes it through. If the app holds stock (a desk, a seat) for an open checkout, it must release it itself when the checkout expires: on `checkout.session.expired` via `PaymentCheckoutUpdated`, and as a fallback when it sees an `OPEN` checkout past its expiry (expire it then).
