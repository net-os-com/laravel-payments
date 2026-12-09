# Refunds

[Home](Home.md) › Refunds

The package does not start refunds. The account holder refunds a payment in their Stripe dashboard, fully or partly, and the package tells the app about it.

## From Stripe to the app

1. The account holder refunds the payment in Stripe. Checkouts are direct charges on the connected account, so the money comes out of that account's balance.
2. Stripe sends `charge.refunded` to the snapshot event destination of connected accounts. Subscribe that destination to the event (see [Webhooks](Webhooks.md#event-destinations)).
3. `StripeWebhookDriver::refundedPayment()` maps the charge in the event to `RefundedPaymentData`.
4. `ProcessWebhookEventJob` dispatches `NetOS\Payments\Events\PaymentRefunded`.

## PaymentRefunded

| Property | Type | Meaning |
| --- | --- | --- |
| `provider` | `Provider` | |
| `providerAccountId` | `string` | The connected account the payment was made on. |
| `refund` | `RefundedPaymentData` | See below. |

`RefundedPaymentData`:

| Property | Type | Stripe source |
| --- | --- | --- |
| `providerPaymentId` | `string` | The charge's `payment_intent` (`pi_...`): the same id as `ProviderCheckoutData::$providerPaymentId`. |
| `amountRefunded` | `int` | `charge.amount_refunded`, minor units. **Everything refunded on the payment so far**, not only this refund. |
| `isFullyRefunded` | `bool` | `charge.refunded`: nothing is left to refund. |

A `charge.refunded` event whose charge has no PaymentIntent id is stored and skipped.

## What the host app does

```php
use NetOS\Payments\Events\PaymentRefunded;
use NetOS\Payments\Models\PaymentAccount;

class UpdatePaymentOnRefunded
{
    public function handle(PaymentRefunded $event): void
    {
        $account = PaymentAccount::query()
            ->where('provider', $event->provider)
            ->where('provider_account_id', $event->providerAccountId)
            ->first();

        if (! $account?->owner instanceof Tenant) {
            return;
        }

        $account->owner->run(function () use ($event): void {
            Payment::query()
                ->where('provider_payment_id', $event->refund->providerPaymentId)
                ->update([
                    'refunded_amount' => $event->refund->amountRefunded,
                    'status' => $event->refund->isFullyRefunded ? 'refunded' : 'paid',
                ]);
        });
    }
}
```

- **Find the payment by `providerPaymentId`.** Store `ProviderCheckoutData::$providerPaymentId` on the app's payment record when the checkout is paid.
- **Set the refunded amount, do not add to it.** `amountRefunded` is cumulative, so setting it makes a redelivered event harmless.
- **Decide what a refund means in the app**: cancel the booking, free the desk, notify someone. The package knows nothing about what was paid for.
- **Switch to the owner yourself.** The job runs without tenancy, like every webhook listener. See [Webhooks](Webhooks.md#tenancy-in-listeners).

## Refunds and invoices

The package creates no credit notes. When the account holder refunds on the invoice in Stripe, Stripe adds a credit note to it, and `Payments::invoices()->find()` then reports `partially_credited` or `credited`. Call `find()` again after `PaymentRefunded` if the app shows the invoice status. See [Invoices](Invoices.md#status).

## Not included

- No refund call from the app. To offer one, link the account holder to their dashboard (`Payments::accounts($context)->dashboardUrl($context)`).
- Only `charge.refunded` is handled. A refund that fails or is canceled afterwards is not reported.
- A refund does not change a discount code: a refunded one-time code stays used.
- The package stores no refunds; the event is the only record besides the row in `payment_webhook_events`.
