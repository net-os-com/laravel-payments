<?php

namespace NetOS\Payments\Contracts;

use Closure;
use Illuminate\Support\Collection;
use NetOS\Payments\Data\CreateDiscountCodeData;
use NetOS\Payments\Data\DiscountCodeChangeData;
use NetOS\Payments\Data\DiscountValidationData;
use NetOS\Payments\Exceptions\DiscountCodeExistsException;
use NetOS\Payments\Models\PaymentDiscountCode;
use NetOS\Payments\PaymentContext;

/**
 * Discount codes that live at the provider and are mirrored in payment_discount_codes. The checkout applies the code
 * and the provider counts its use.
 */
interface ManagesDiscountCodes
{
    /**
     * Creates the code at the provider and in the mirror, or in neither of them.
     *
     * @throws DiscountCodeExistsException when the account already has an active code with the same text
     */
    public function create(PaymentContext $context, CreateDiscountCodeData $data): PaymentDiscountCode;

    /**
     * Changes the name and description, the only values that can change after creating.
     */
    public function rename(
        PaymentContext $context,
        PaymentDiscountCode $discountCode,
        string $name,
        ?string $description,
    ): PaymentDiscountCode;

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
     * Copies every code of the account to the mirror, including the ones created at the provider that the application
     * could have created too.
     *
     * @param null|Closure(string): void $report Receives a line per code, and why a code is left out.
     */
    public function sync(PaymentContext $context, ?Closure $report = null): void;

    /**
     * Copies the code a PaymentDiscountCodeChanged event is about to the mirror.
     */
    public function applyChange(PaymentContext $context, DiscountCodeChangeData $change): void;

    /**
     * @return Collection<int, PaymentDiscountCode>
     */
    public function list(PaymentContext $context): Collection;
}
