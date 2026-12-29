# Discount codes

[Home](Home.md) › Discount Codes

Percentage discount codes that a customer types. A code lives at Stripe as a coupon with a promotion code on the connected account, and is mirrored in `payment_discount_codes`. The checkout applies the code and Stripe counts its use.

## Contract

```php
interface ManagesDiscountCodes
{
    public function create(PaymentContext $context, CreateDiscountCodeData $data): PaymentDiscountCode;

    /** Changes the name and description, the only values that can change after creating. */
    public function rename(PaymentContext $context, PaymentDiscountCode $discountCode, string $name, ?string $description): PaymentDiscountCode;

    /** Turns the code on or off; the discount and its usage history are kept. */
    public function setActive(PaymentContext $context, PaymentDiscountCode $discountCode, bool $isActive, ?int $actorId = null): PaymentDiscountCode;

    /** Checks whether the customer can use the code now. */
    public function validate(PaymentContext $context, string $code): DiscountValidationData;

    /** Copies the provider's usage count to the mirror after a paid checkout used the code. */
    public function syncRedemptions(PaymentContext $context, PaymentDiscountCode $discountCode): PaymentDiscountCode;

    /** Copies every code of the account to the mirror. */
    public function sync(PaymentContext $context, ?Closure $report = null): void;

    /** Copies the code a PaymentDiscountCodeChanged event is about to the mirror. */
    public function applyChange(PaymentContext $context, DiscountCodeChangeData $change): void;

    public function list(PaymentContext $context): Collection; // Collection<int, PaymentDiscountCode>
}
```

`Payments::discounts()` returns the driver named in `config('payments.drivers.discount_codes')` (default `stripe`, `StripeDiscountCodeDriver`).

## What is stored where

| | Stripe | Mirror row |
| --- | --- | --- |
| Percentage | coupon `percent_off` | `percent_off` |
| Name | coupon `name`, at most 40 characters | `name` |
| What the customer types | promotion code `code` | `code` |
| Single use | promotion code `max_redemptions: 1` | `type = one_time` |
| End date | coupon `redeem_by`, promotion code `expires_at` | `valid_until` |
| Start date | no field | `valid_from` |
| Description | coupon metadata `description` | `description` |
| Usage count | promotion code `times_redeemed` | `times_redeemed`, a copy |
| On or off | promotion code `active` | `deactivated_at`, `deactivated_by` |
| Who created it | metadata `source: app` on codes made by `create()` | `source` (`app` or `provider`) |
| Deleted | the coupon is gone | `deleted_at` |

The mirror keeps what Stripe has no field for, and lets the app list and validate codes without calling Stripe.

## Types

`DiscountCodeType`:

| Case | Value | Meaning |
| --- | --- | --- |
| `ONE_TIME` | `one_time` | Works once, then counts as used. Stripe: `max_redemptions: 1`. |
| `LONG_TERM` | `long_term` | Anyone can use it between its start and end date, any number of times. |

Only percentage discounts exist (`percent_off`, unsigned tiny integer).

## Creating a code

```php
$code = Payments::discounts()->create($context, new CreateDiscountCodeData(
    type: DiscountCodeType::LONG_TERM,
    name: 'Spring offer',
    description: 'Ten percent off in April',
    code: 'spring-26',
    percentOff: 10,
    validFrom: CarbonImmutable::parse('2026-04-01'),
    validUntil: CarbonImmutable::parse('2026-04-30'),   // inclusive
    createdBy: $user->id,
    metadata: ['merchant_id' => '42'],
));
```

### CreateDiscountCodeData

| Property | Type | Notes |
| --- | --- | --- |
| `type` | `DiscountCodeType` | |
| `name` | `string` | Stripe coupon name is truncated to 40 characters. |
| `description` | `?string` | Stored in the metadata of the coupon, which has no description of its own. |
| `code` | `string` | What the customer types. Stored upper-cased with `mb_strtoupper()`. |
| `percentOff` | `int` | 1 to 100 makes sense; the package does not validate it. |
| `validFrom` | `CarbonImmutable` | Stored in the mirror only (Stripe has no start date). |
| `validUntil` | `?CarbonImmutable` | Inclusive; `null` = no end. Stripe: `redeem_by` and `expires_at` at the end of that day. |
| `createdBy` | `?int` | Id of the user who created it. |
| `metadata` | `array<string, string>` | Stripe coupon and promotion code metadata; not stored in the mirror. |

The package does not validate input. The app should check at least: the code format, uniqueness of an active code in `payment_discount_codes.code` (the column is not unique, because Stripe accepts a code again once the earlier one is inactive), percent range and `validUntil >= validFrom`.

### What is created

```mermaid
sequenceDiagram
    participant App
    participant Drv as StripeDiscountCodeDriver
    participant Stripe
    participant DB as payment_discount_codes

    App->>Drv: create(ctx, data)
    Drv->>Stripe: GET promotion_codes {code, active: true}
    Note over Drv,Stripe: DiscountCodeExistsException when one is found
    Drv->>Stripe: POST coupons {name, percent_off, duration: once, redeem_by?, metadata} (Stripe-Account)
    Stripe-->>Drv: coupon
    Drv->>Stripe: POST promotion_codes {promotion: {type: coupon, coupon}, code, max_redemptions?, expires_at?, metadata}
    Stripe-->>Drv: promotion code
    Drv->>DB: insert (provider ids, times_redeemed)
    alt promotion code call or insert fails
        Drv->>Stripe: DELETE coupons/{id} (errors ignored)
        Drv-->>App: rethrow
    end
    Drv-->>App: PaymentDiscountCode
```

- `create()` needs a connected account (`$context->requireAccount()`).
- `duration: once` applies to one payment (relevant for subscriptions only; Checkout here is `mode: payment`).
- The row stores `provider = stripe`, `provider_account_id`, `provider_promotion_code_id` (`promo_...`) and `provider_coupon_id`.
- When the account already has an active code with the same text, `create()` throws `DiscountCodeExistsException` before it creates anything.
- If the promotion code call or storing the row fails after the coupon was created, the driver deletes the coupon again (a failure of that delete is ignored and not reported) and rethrows the original exception. Deleting the coupon also ends its promotion code, so the code exists at Stripe and in the mirror, or in neither.

## Validating a code

```php
$result = Payments::discounts()->validate($context, $typedCode);
```

`StripeDiscountCodeDriver::validate()` only reads the mirror; it does not call Stripe.

1. Finds the row with `whereCode($code)` (trims and upper-cases the input), `provider = stripe` and `provider_account_id = $context->providerAccountId`. A code only works on the account it was created on.
2. No row: `DiscountValidationData::invalid('This code does not exist.')`.
3. Otherwise asks the row's computed `status` for a `reason()`. `null` reason: valid.

```php
class DiscountValidationData extends Data
{
    public bool $isValid;
    public ?string $reason;                       // message for the customer
    public ?PaymentDiscountCode $discountCode;    // also set when invalid but found
}
```

A code created on an earlier connected account is therefore reported as `This code does not exist.`

### Statuses and reasons

`PaymentDiscountCode::$status` is a computed attribute (not a column), evaluated in this order:

| Order | Condition | `DiscountCodeStatus` | `reason()` |
| --- | --- | --- | --- |
| 1 | `deleted_at` is set | `DELETED` | This code is no longer valid. |
| 2 | type `ONE_TIME` and `times_redeemed > 0` | `USED` | This code has already been used. |
| 3 | `valid_until` before today | `EXPIRED` | This code is no longer valid. |
| 4 | `deactivated_at` is set | `INACTIVE` | This code is no longer valid. |
| 5 | `valid_from` after today | `SCHEDULED` | This code is not valid yet. |
| 6 | otherwise | `ACTIVE` | `null` (valid) |

"Today" is `today()` in the app's timezone. The scope `whereStatusIn()` filters on the same rules in the database.

### valid_from handling

Stripe promotion codes have no start date, so `valid_from` exists only in the mirror.

- When the customer types the code **in the app**, `validate()` rejects it before `valid_from` (`SCHEDULED`).
- Checkout never shows Stripe's own code field (`allow_promotion_codes` is never set), so a code can only reach Stripe through `CreateCheckoutData::$providerPromotionCodeId`.

Pass a `providerPromotionCodeId` only for a code that `validate()` accepted; the package does not check the start date again in `StripeCheckoutDriver::create()`.

## Applying a code at checkout

Send full prices and the promotion code:

```php
new CreateCheckoutData(
    // ...
    providerPromotionCodeId: $result->discountCode->provider_promotion_code_id,
);
```

Stripe applies the coupon; `ProviderCheckoutData::$amountDiscount` reports the discount.

## Syncing redemptions

Stripe counts the redemption itself. Call `syncRedemptions()` once the checkout is paid, so the mirror follows:

```php
Payments::discounts()->syncRedemptions($context, $code);
```

The driver retrieves the promotion code on the code's own `provider_account_id` and copies `times_redeemed` into the row.

The mirror learns about a redemption through this call, `setActive()`, `sync()` or a `promotion_code.updated` webhook. Until then `validate()` still accepts a `ONE_TIME` code that was already used. Stripe enforces `max_redemptions` itself, so the limit holds at Stripe either way.

## Activating and deactivating

```php
Payments::discounts()->setActive($context, $code, isActive: false, actorId: $user->id);
```

Updates the promotion code's `active` at Stripe (on the code's own `provider_account_id`), copies `times_redeemed`, and sets or clears `deactivated_at` / `deactivated_by`.

The discount and its usage history are kept. The package never deletes codes at Stripe.

## Renaming

```php
Payments::discounts()->rename($context, $code, name: 'Spring offer', description: null);
```

Updates the coupon's name (truncated to 40 characters) and its `description` metadata at Stripe, and then the row. The other values can not change: a Stripe coupon is fixed after creating.

A coupon that is renamed in Stripe also renames its code in the mirror, through `applyChange()` and `sync()`. The description is not copied back.

## Codes created in Stripe

Subscribe the snapshot event destination to `coupon.created`, `coupon.updated`, `coupon.deleted`, `promotion_code.created` and `promotion_code.updated`. For each of them `ProcessWebhookEventJob` dispatches `PaymentDiscountCodeChanged`. The mirror is in the tenant database, so the app selects the tenant and passes the change on:

```php
Payments::discounts()->applyChange(new PaymentContext($event->provider, $event->providerAccountId), $event->change);
```

`applyChange()` reads the current values from Stripe instead of the payload, because events can arrive in any order. `sync()` does the same for every code of the account; call it when an account becomes active. Pass a closure to receive a line per code, with the reason when one is left out, and the coupons without a promotion code.

A code from Stripe is only stored when the app could have created it: a whole percentage, for one use (on the promotion code or the coupon) or without a maximum, not limited to products, customers, first orders or a minimum amount. It gets `source = provider`, its creation date as `valid_from`, and the earliest expiry of the coupon and the promotion code as `valid_until`. A code with metadata `source: app` that has no row yet is skipped, because `create()` stores it.

Stripe also deactivates a code that is used up or expired. That does not set `deactivated_at`. For other codes `deactivated_at` is the moment the app heard about it, because Stripe does not keep that date.

## Listing

`list()` returns the rows of `payment_discount_codes` with `provider = stripe` and `provider_account_id = $context->providerAccountId`, newest first. Codes of an earlier connected account are left out.

## Security

- `validate()` is an oracle for which codes exist. The package does not rate limit it; throttle the endpoint that calls it.
- Codes must have enough entropy if they are meant to be private. Short or guessable codes can be brute-forced through any public quote or checkout endpoint.
- Codes are compared case-insensitively (stored upper case).
