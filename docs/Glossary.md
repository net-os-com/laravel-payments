# Glossary

[Home](Home.md) › Glossary

| Term | Meaning |
| --- | --- |
| **Account holder** | The person or business that owns a connected account and completes onboarding. In Net OS: the workspace operator. |
| **Accounts v2** | Stripe's `v2/core/accounts` API, used to create and read connected accounts with configurations (`merchant`) instead of account types. |
| **Capability** | A unit of payment functionality with its own contract and manager: accounts, checkouts, invoices, discount codes, webhooks. |
| **Central connection** | `payments.connections.central`: the database of `payment_accounts` and `payment_webhook_events`, shared by all tenants. |
| **Checkout** | A hosted payment page. With Stripe a Checkout Session (`cs_...`). |
| **Connected account** | A merchant's Stripe account under the platform (`acct_...`). |
| **Coupon** | Stripe object holding the discount percentage. |
| **Customer details** | `CustomerDetailsData`: the billing details the customer entered in Stripe Checkout (name, email, company, address, tax id), returned as `ProviderCheckoutData::$customer`. |
| **Direct charge** | A charge created on the connected account (`Stripe-Account` header); funds and refunds are on that account. |
| **Driver** | A class implementing a capability contract, e.g. `StripeCheckoutDriver`. |
| **Event destination** | Stripe's configuration that sends events to a URL, with its own signing secret. |
| **Host app** | The Laravel application that installs the package. |
| **Inclusive tax** | Tax included in the price; the default. With exclusive tax the provider adds it to the price. |
| **Manager** | An `Illuminate\Support\Manager` per capability that creates and caches drivers. |
| **Merchant** | Whoever receives the money. Usually a tenant. |
| **Minor units** | Integer amounts in the currency's smallest unit (cents). |
| **Mirror** | The `payment_discount_codes` row of a Stripe code, keeping fields Stripe has no place for. |
| **Onboarding link** | A single-use Stripe account link where the account holder provides their details. |
| **Owner** | The host app model a `PaymentAccount` belongs to (`owner_type`, `owner_id`). |
| **Partially credited** | Invoice status when the credit notes on a Stripe invoice are above 0 but below its total; `credited` once they reach it. |
| **`PaymentContext`** | Immutable value passed to driver calls: the provider and the merchant's account id. |
| **`PaymentRefunded`** | Event dispatched when Stripe reports a refund on a payment (`charge.refunded`). It carries the payment id, the total refunded so far and whether the payment is fully refunded. |
| **Platform** | The Stripe account of the host app's operator, whose secret key is `STRIPE_SECRET`. |
| **Promotion code** | Stripe object with the customer-facing code for a coupon (`promo_...`), with redemption limits and expiry. Its id is stored in `provider_promotion_code_id` and passed to the checkout as `providerPromotionCodeId`. |
| **Provider (PSP)** | Payment service provider. `Provider` enum; only `stripe`. |
| **Returning customer** | A customer that already exists on the connected account (`cus_...`). Passing its id as `CreateCheckoutData::$providerCustomerId` reuses it instead of creating a new one. |
| **Snapshot event** | A classic (v1) Stripe event carrying the full object. |
| **Statement descriptor** | The text on the customer's bank statement. |
| **Stripe Tax** | Stripe's tax calculation, turned on in every checkout (`automatic_tax`). |
| **Sync redemptions** | `syncRedemptions()`: copy Stripe's usage count of a promotion code to the mirror (`times_redeemed`) after a paid checkout. |
| **Tenant connection** | `payments.connections.tenant`: the database of `payment_discount_codes`; with stancl/tenancy the current tenant's database. |
| **Thin event** | A v2 Stripe event (`object: v2.core.event`) carrying only a reference to the changed object. |
