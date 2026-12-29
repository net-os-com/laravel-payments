<?php

namespace NetOS\Payments\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use NetOS\Payments\Actions\DeactivatePaymentAccountAction;
use NetOS\Payments\Actions\SyncPaymentAccountAction;
use NetOS\Payments\Data\ProviderEventData;
use NetOS\Payments\Events\PaymentCheckoutUpdated;
use NetOS\Payments\Events\PaymentDiscountCodeChanged;
use NetOS\Payments\Events\PaymentRefunded;
use NetOS\Payments\Facades\Payments;
use NetOS\Payments\Models\PaymentAccount;
use NetOS\Payments\Models\PaymentWebhookEvent;
use Throwable;

/**
 * Not unique on purpose: a redelivery must be able to queue an event again when an earlier dispatch was lost. The job
 * skips processed events, and what it announces is safe to handle twice.
 */
class ProcessWebhookEventJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(public readonly int $webhookEventId)
    {
        $this->onQueue(config('payments.queue'));
    }

    public function handle(): void
    {
        $event = PaymentWebhookEvent::query()->findOrFail($this->webhookEventId);

        if ($event->processed_at !== null) {
            return;
        }

        $event->increment('attempts');

        try {
            $this->process($event);
            $event->update(['processed_at' => now(), 'failed_at' => null, 'exception' => null]);
        } catch (Throwable $exception) {
            $event->update(['failed_at' => now(), 'exception' => (string) $exception]);

            throw $exception;
        }
    }

    private function process(PaymentWebhookEvent $event): void
    {
        if ($event->provider_account_id === null) {
            return;
        }

        $webhooks = Payments::webhooks($event->provider);
        $data = new ProviderEventData(
            provider: $event->provider,
            providerEventId: $event->provider_event_id,
            type: $event->type,
            providerAccountId: $event->provider_account_id,
            payload: $event->payload,
        );

        $checkoutId = $webhooks->checkoutId($data);

        if ($checkoutId !== null) {
            PaymentCheckoutUpdated::dispatch($event->provider, $event->provider_account_id, $checkoutId);

            return;
        }

        $refund = $webhooks->refundedPayment($data);

        if ($refund !== null) {
            PaymentRefunded::dispatch($event->provider, $event->provider_account_id, $refund);

            return;
        }

        $discountCodeChange = $webhooks->discountCodeChange($data);

        if ($discountCodeChange !== null) {
            PaymentDiscountCodeChanged::dispatch($event->provider, $event->provider_account_id, $discountCodeChange);

            return;
        }

        $isDisconnected = $webhooks->isAccountDisconnected($event->type);

        // Unknown types are stored and skipped.
        if (! $isDisconnected && ! $webhooks->isAccountEvent($event->type)) {
            return;
        }

        $account = PaymentAccount::query()
            ->where('provider', $event->provider)
            ->where('provider_account_id', $event->provider_account_id)
            ->first();

        if ($account === null) {
            return;
        }

        if ($isDisconnected) {
            DeactivatePaymentAccountAction::make()->handle($account);

            return;
        }

        SyncPaymentAccountAction::make()->handle($account);
    }
}
