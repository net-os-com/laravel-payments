<?php

namespace NetOS\Payments\Drivers\Stripe;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use NetOS\Payments\Contracts\ManagesDiscountCodes;
use NetOS\Payments\Data\CreateDiscountCodeData;
use NetOS\Payments\Data\DiscountValidationData;
use NetOS\Payments\Enums\DiscountCodeType;
use NetOS\Payments\Enums\Provider;
use NetOS\Payments\Models\PaymentDiscountCode;
use NetOS\Payments\PaymentContext;
use Stripe\StripeClient;
use Throwable;

/**
 * A coupon with a promotion code on the connected account, mirrored locally. The coupon holds the percentage; the
 * promotion code holds what the customer types, how often it can be used and until when.
 */
class StripeDiscountCodeDriver implements ManagesDiscountCodes
{
    private const int COUPON_NAME_MAX_LENGTH = 40;

    public function __construct(
        private readonly StripeClient $stripe,
    ) {}

    public function create(PaymentContext $context, CreateDiscountCodeData $data): PaymentDiscountCode
    {
        $accountId = $context->requireAccount();
        $options = ['stripe_account' => $accountId];
        $code = mb_strtoupper($data->code);
        $expiresAt = $data->validUntil?->endOfDay()->getTimestamp();

        $coupon = $this->stripe->coupons->create(array_filter([
            'name' => mb_substr($data->name, 0, self::COUPON_NAME_MAX_LENGTH),
            'percent_off' => $data->percentOff,
            'duration' => 'once',
            'redeem_by' => $expiresAt,
            'metadata' => $data->metadata,
        ], fn (mixed $value): bool => $value !== null), $options);

        try {
            $promotionCode = $this->stripe->promotionCodes->create(array_filter([
                'promotion' => ['type' => 'coupon', 'coupon' => $coupon->id],
                'code' => $code,
                'max_redemptions' => $data->type === DiscountCodeType::ONE_TIME ? 1 : null,
                'expires_at' => $expiresAt,
                'metadata' => $data->metadata,
            ], fn (mixed $value): bool => $value !== null), $options);
        } catch (Throwable $exception) {
            // Without its promotion code the coupon is unusable; remove it so no orphan is left at Stripe.
            rescue(fn () => $this->stripe->coupons->delete($coupon->id, [], $options), report: false);

            throw $exception;
        }

        return PaymentDiscountCode::query()->create([
            'name' => $data->name,
            'description' => $data->description,
            'code' => $code,
            'type' => $data->type,
            'percent_off' => $data->percentOff,
            'valid_from' => $data->validFrom,
            'valid_until' => $data->validUntil,
            'provider' => Provider::STRIPE,
            'provider_account_id' => $accountId,
            'provider_promotion_code_id' => $promotionCode->id,
            'provider_coupon_id' => $coupon->id,
            'times_redeemed' => $promotionCode->times_redeemed,
            'created_by' => $data->createdBy,
        ]);
    }

    public function setActive(
        PaymentContext $context,
        PaymentDiscountCode $discountCode,
        bool $isActive,
        ?int $actorId = null,
    ): PaymentDiscountCode {
        $promotionCode = $this->stripe->promotionCodes->update(
            $discountCode->provider_promotion_code_id,
            ['active' => $isActive],
            ['stripe_account' => $discountCode->provider_account_id],
        );

        $discountCode->update([
            'times_redeemed' => $promotionCode->times_redeemed,
            'deactivated_at' => $isActive ? null : now(),
            'deactivated_by' => $isActive ? null : $actorId,
        ]);

        return $discountCode;
    }

    /**
     * A code only works on the account it was created on. Stripe enforces the usage limit and the end date itself; the
     * mirror adds the start date.
     */
    public function validate(PaymentContext $context, string $code): DiscountValidationData
    {
        $discountCode = $this->query($context)->whereCode($code)->first();

        if ($discountCode === null) {
            return DiscountValidationData::invalid('This code does not exist.');
        }

        $reason = $discountCode->status->reason();

        return $reason === null
            ? new DiscountValidationData(true, null, $discountCode)
            : DiscountValidationData::invalid($reason, $discountCode);
    }

    public function syncRedemptions(PaymentContext $context, PaymentDiscountCode $discountCode): PaymentDiscountCode
    {
        $promotionCode = $this->stripe->promotionCodes->retrieve(
            $discountCode->provider_promotion_code_id,
            [],
            ['stripe_account' => $discountCode->provider_account_id],
        );

        $discountCode->update(['times_redeemed' => $promotionCode->times_redeemed]);

        return $discountCode;
    }

    public function list(PaymentContext $context): Collection
    {
        return $this->query($context)->latest()->get();
    }

    /**
     * @return Builder<PaymentDiscountCode>
     */
    private function query(PaymentContext $context): Builder
    {
        return PaymentDiscountCode::query()
            ->where('provider', Provider::STRIPE)
            ->where('provider_account_id', $context->providerAccountId);
    }
}
