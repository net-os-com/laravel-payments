<?php

namespace NetOS\Payments\Drivers\Stripe;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use NetOS\Payments\Contracts\TranslatesWebhooks;
use NetOS\Payments\Data\DiscountCodeChangeData;
use NetOS\Payments\Data\ProviderEventData;
use NetOS\Payments\Data\RefundedPaymentData;
use NetOS\Payments\Enums\Provider;
use Stripe\Webhook;
use UnexpectedValueException;
use Stripe\WebhookSignature;

/**
 * Accepts both payload styles on one route: snapshot events of connected accounts (v1) and thin events (v2), each
 * signed with the secret of its own event destination.
 */
class StripeWebhookDriver implements TranslatesWebhooks
{
    public function __construct(
        private readonly ?string $snapshotSecret,
        private readonly ?string $thinSecret,
    ) {}

    public function translate(Request $request): ProviderEventData
    {
        $payload = $request->getContent();
        $signature = (string) $request->header('Stripe-Signature');
        $decoded = json_decode($payload, true);

        // A body that is not a JSON object can not be a signed Stripe event.
        if (! is_array($decoded)) {
            throw new UnexpectedValueException('The webhook body is not valid JSON.');
        }

        if (($decoded['object'] ?? null) === 'v2.core.event') {
            WebhookSignature::verifyHeader($payload, $signature, (string) $this->thinSecret, Webhook::DEFAULT_TOLERANCE);

            $relatedObject = $decoded['related_object'] ?? null;

            return new ProviderEventData(
                provider: Provider::STRIPE,
                providerEventId: $decoded['id'],
                type: $decoded['type'],
                providerAccountId: ($relatedObject['type'] ?? null) === 'v2.core.account'
                    ? $relatedObject['id']
                    : ($decoded['context'] ?? null),
                payload: $decoded,
            );
        }

        $event = Webhook::constructEvent($payload, $signature, (string) $this->snapshotSecret);

        return new ProviderEventData(
            provider: Provider::STRIPE,
            providerEventId: $event->id,
            type: $event->type,
            providerAccountId: $event->account ?? null,
            payload: $decoded,
        );
    }

    public function checkoutId(ProviderEventData $event): ?string
    {
        if (! str_starts_with($event->type, 'checkout.session.')) {
            return null;
        }

        $id = $event->payload['data']['object']['id'] ?? null;

        return is_string($id) ? $id : null;
    }

    public function refundedPayment(ProviderEventData $event): ?RefundedPaymentData
    {
        if ($event->type !== 'charge.refunded') {
            return null;
        }

        $charge = $event->payload['data']['object'] ?? [];
        $paymentIntentId = $charge['payment_intent'] ?? null;

        if (! is_string($paymentIntentId)) {
            return null;
        }

        return new RefundedPaymentData(
            providerPaymentId: $paymentIntentId,
            amountRefunded: (int) ($charge['amount_refunded'] ?? 0),
            isFullyRefunded: (bool) ($charge['refunded'] ?? false),
        );
    }

    public function discountCodeChange(ProviderEventData $event): ?DiscountCodeChangeData
    {
        $isCoupon = in_array($event->type, ['coupon.created', 'coupon.updated', 'coupon.deleted'], true);

        if (! $isCoupon && ! in_array($event->type, ['promotion_code.created', 'promotion_code.updated'], true)) {
            return null;
        }

        $id = $event->payload['data']['object']['id'] ?? null;

        if (! is_string($id)) {
            return null;
        }

        return new DiscountCodeChangeData(
            providerCouponId: $isCoupon ? $id : null,
            providerPromotionCodeId: $isCoupon ? null : $id,
            isDeleted: $event->type === 'coupon.deleted',
            occurredAt: CarbonImmutable::createFromTimestamp($event->payload['created'] ?? now()->getTimestamp()),
        );
    }

    public function isAccountEvent(string $type): bool
    {
        // The v1 account carries the invoice settings, the tax settings have events of their own.
        return str_starts_with($type, 'v2.core.account') || in_array($type, ['account.updated', 'tax.settings.updated'], true);
    }

    public function isAccountDisconnected(string $type): bool
    {
        return $type === 'account.application.deauthorized';
    }
}
