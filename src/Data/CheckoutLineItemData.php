<?php

namespace NetOS\Payments\Data;

use Spatie\LaravelData\Data;

class CheckoutLineItemData extends Data
{
    public function __construct(
        public string $description,
        /** Minor units, incl. or excl. tax as set by CreateCheckoutData::$taxBehavior. */
        public int $unitAmount,
        public int $quantity = 1,
    ) {}
}
