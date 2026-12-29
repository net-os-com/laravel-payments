<?php

namespace NetOS\Payments\Data;

use Carbon\CarbonImmutable;
use Spatie\LaravelData\Data;

/**
 * Which discount code changed at the provider. It holds no values: events can arrive in any order, so the driver
 * reads the current ones.
 */
class DiscountCodeChangeData extends Data
{
    public function __construct(
        public ?string $providerCouponId,
        /** Null when every code of the coupon is affected. */
        public ?string $providerPromotionCodeId,
        public bool $isDeleted,
        public CarbonImmutable $occurredAt,
    ) {}
}
