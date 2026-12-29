<?php

namespace NetOS\Payments\Contracts;

use Illuminate\Http\Request;
use NetOS\Payments\Data\DiscountCodeChangeData;
use NetOS\Payments\Data\ProviderEventData;
use NetOS\Payments\Data\RefundedPaymentData;

interface TranslatesWebhooks
{
    /**
     * Verifies the request's signature and maps it to a provider-neutral event.
     */
    public function translate(Request $request): ProviderEventData;

    /**
     * Whether the event says something changed on a payment account.
     */
    public function isAccountEvent(string $type): bool;

    /**
     * Whether the event says the account holder disconnected their account from the platform.
     */
    public function isAccountDisconnected(string $type): bool;

    /**
     * The checkout the event is about, or null when it is not a checkout event.
     */
    public function checkoutId(ProviderEventData $event): ?string;

    /**
     * The payment that was refunded at the provider, or null when it is not a refund event.
     */
    public function refundedPayment(ProviderEventData $event): ?RefundedPaymentData;

    /**
     * The discount code that changed at the provider, or null when the event is not about one.
     */
    public function discountCodeChange(ProviderEventData $event): ?DiscountCodeChangeData;
}
