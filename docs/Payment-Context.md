# Payment Context

[Home](Home.md) › Payment Context

`NetOS\Payments\PaymentContext` says whose money a call handles: the provider and the merchant's account there. It is a `final readonly` class, passed to every driver method of accounts, checkouts, invoices and discount codes, so drivers keep no state.

```php
final readonly class PaymentContext
{
    public function __construct(
        public Provider $provider,
        public ?string $providerAccountId,
    ) {}

    public function withAccount(?string $providerAccountId): self;
    public function requireAccount(): string;
}
```

| Property | Type | Meaning |
| --- | --- | --- |
| `provider` | `Provider` | The payment provider. Picks the accounts and checkouts driver. Only `Provider::STRIPE` (`stripe`) exists. |
| `providerAccountId` | `?string` | The merchant's account at the provider (a Stripe `acct_...` id). `null` before an account is connected. |

## Methods

| Method | Returns | Use |
| --- | --- | --- |
| `withAccount(?string $providerAccountId)` | `self` | The same provider with another account. Used right after creating an account, and to act on a payment made on an earlier account. |
| `requireAccount()` | `string` | The account id, or throws `AccountNotConnectedException` ("No payment account is connected."). |

## Where the account id is used

| Call | Account used |
| --- | --- |
| `accounts($context)->create()` | None; the context may have `providerAccountId = null`. |
| Other `accounts($context)` methods, except `dashboardUrl()` | `$context->requireAccount()` |
| `checkouts($context)->create()`, `fetch()`, `expire()` | `$context->requireAccount()` |
| `invoices()->find()` | `$context->requireAccount()` |
| `discounts()->create()` | `$context->requireAccount()` |
| `discounts()->validate()`, `list()` | `$context->providerAccountId`; without an account no code matches. |
| `discounts()->setActive()`, `syncRedemptions()` | The code's own `provider_account_id`, not the context. |

`Payments::webhooks()` takes a `Provider`, not a context.

## Who builds it

The host app builds the context in its `ResolvesPaymentContext` implementation:

```php
interface ResolvesPaymentContext
{
    public function current(): PaymentContext;
}
```

```php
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

The package never resolves that contract. It builds a context itself in one place: `SyncPaymentAccountAction` creates `new PaymentContext($account->provider, $account->provider_account_id)` from the `PaymentAccount` it syncs.

## A payment on an earlier account

A merchant can disconnect and connect another account. A checkout, invoice or customer lives on the account it was created on, so store the account id with the payment and rebuild the context for it:

```php
$context = app(ResolvesPaymentContext::class)->current()->withAccount($payment->provider_account_id);

$invoice = Payments::invoices()->find($context, $payment->provider_invoice_id);
```
