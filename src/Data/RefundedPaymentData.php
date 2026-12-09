<?php

namespace NetOS\Payments\Data;

use Spatie\LaravelData\Data;

class RefundedPaymentData extends Data
{
    public function __construct(
        public string $providerPaymentId,
        /** Minor units: everything refunded on the payment so far, not only this refund. */
        public int $amountRefunded,
        public bool $isFullyRefunded,
    ) {}
}
