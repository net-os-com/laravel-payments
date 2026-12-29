<?php

namespace NetOS\Payments\Events;

use Illuminate\Foundation\Events\Dispatchable;
use NetOS\Payments\Data\DiscountCodeChangeData;
use NetOS\Payments\Enums\Provider;

/**
 * A discount code was created, changed or deleted at the provider. The mirror lives with the bookings, so the
 * application selects the right database and passes the change to Payments::discounts()->applyChange().
 */
class PaymentDiscountCodeChanged
{
    use Dispatchable;

    public function __construct(
        public readonly Provider $provider,
        public readonly string $providerAccountId,
        public readonly DiscountCodeChangeData $change,
    ) {}
}
