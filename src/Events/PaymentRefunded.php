<?php

namespace NetOS\Payments\Events;

use Illuminate\Foundation\Events\Dispatchable;
use NetOS\Payments\Data\RefundedPaymentData;
use NetOS\Payments\Enums\Provider;

/**
 * Money of a payment was returned at the provider, e.g. from its dashboard. The application updates its own record.
 */
class PaymentRefunded
{
    use Dispatchable;

    public function __construct(
        public readonly Provider $provider,
        public readonly string $providerAccountId,
        public readonly RefundedPaymentData $refund,
    ) {}
}
