<?php

namespace NetOS\Payments\Contracts;

use Illuminate\Support\Collection;
use NetOS\Payments\Data\CreateDiscountCodeData;
use NetOS\Payments\Data\DiscountValidationData;
use NetOS\Payments\Models\PaymentDiscountCode;
use NetOS\Payments\PaymentContext;

/**
 * Discount codes that live at the provider and are mirrored in payment_discount_codes. The checkout applies the code
 * and the provider counts its use.
 */
interface ManagesDiscountCodes
{
    public function create(PaymentContext $context, CreateDiscountCodeData $data): PaymentDiscountCode;

    /**
     * Turns the code on or off; the discount and its usage history are kept.
     */
    public function setActive(
        PaymentContext $context,
        PaymentDiscountCode $discountCode,
        bool $isActive,
        ?int $actorId = null,
    ): PaymentDiscountCode;

    /**
     * Checks whether the customer can use the code now.
     */
    public function validate(PaymentContext $context, string $code): DiscountValidationData;

    /**
     * Copies the provider's usage count to the mirror after a paid checkout used the code.
     */
    public function syncRedemptions(PaymentContext $context, PaymentDiscountCode $discountCode): PaymentDiscountCode;

    /**
     * @return Collection<int, PaymentDiscountCode>
     */
    public function list(PaymentContext $context): Collection;
}
