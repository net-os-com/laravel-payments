# Tax

[Home](Home.md) › Tax

Stripe Tax calculates the tax inside the checkout. The package has no tax contract, manager or driver, and the app never calculates tax itself.

## In the checkout

`StripeCheckoutDriver::create()` sets on every Checkout Session:

| Parameter | Value | Effect |
| --- | --- | --- |
| `automatic_tax.enabled` | `true` | Stripe Tax works out the rate from the customer's billing details. |
| `line_items[].price_data.tax_behavior` | `inclusive` or `exclusive` | `CreateCheckoutData::$taxBehavior`. Inclusive (default): the price already contains the tax. Exclusive: Stripe adds the tax to the price. |
| `billing_address_collection` | `required` | Stripe Tax needs the customer's address. |
| `tax_id_collection.enabled` | `true` | A business customer can enter a tax id. |
| `invoice_creation.invoice_data.rendering_options.amount_tax_display` | `include_inclusive_tax` or `exclude_tax` | The invoice shows the line amounts the way they were sent. |

Consequences:

- With `TaxBehavior::INCLUSIVE` the customer pays exactly the amounts the app sends (`CheckoutLineItemData::$unitAmount`), minus a discount. With `TaxBehavior::EXCLUSIVE` Stripe adds the tax: `amountTotal - amountTax` is what the app sent, minus a discount.
- The app does not know the tax amount before payment. After payment it is in `ProviderCheckoutData::$amountTax`.
- There is no setting to turn Stripe Tax off.

## The account's tax status

Stripe Tax only calculates tax for a connected account that has it set up, including its tax registrations. The account holder does that in their Stripe dashboard. The account driver reports where the account stands:

```php
$config = Payments::accounts($context)->configuration($context);

$config->taxStatus;                 // Stripe's tax settings status, e.g. 'active' or 'pending'
$config->taxRegistrationCountries;  // e.g. ['NL', 'DE']
```

| Property | Source |
| --- | --- |
| `taxStatus` | `tax.settings.retrieve` on the connected account, field `status`. |
| `taxRegistrationCountries` | `tax.registrations.all` with `status: active` on the connected account, all pages; countries upper-cased, without duplicates. |
| `hasHeadOfficeAddress` | `head_office.address` of the same tax settings. |

A `tax.settings.updated` event of a connected account syncs the account, so `payment_accounts.configuration` follows changes in the Stripe dashboard. Add the event to the connected accounts (snapshot) event destination.

The package does not check these before creating a checkout. Show them in the app and tell the account holder what to finish in Stripe.
