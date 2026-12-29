<?php

namespace NetOS\Payments\Drivers\Stripe;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use NetOS\Payments\Contracts\ManagesDiscountCodes;
use NetOS\Payments\Data\CreateDiscountCodeData;
use NetOS\Payments\Data\DiscountCodeChangeData;
use NetOS\Payments\Data\DiscountValidationData;
use NetOS\Payments\Enums\DiscountCodeSource;
use NetOS\Payments\Enums\DiscountCodeStatus;
use NetOS\Payments\Enums\DiscountCodeType;
use NetOS\Payments\Enums\Provider;
use NetOS\Payments\Exceptions\DiscountCodeExistsException;
use NetOS\Payments\Models\PaymentDiscountCode;
use NetOS\Payments\PaymentContext;
use Stripe\Coupon;
use Stripe\Exception\InvalidRequestException;
use Stripe\PromotionCode;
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
        // Tells the webhook and the sync that the application created this code.
        $metadata = [...$data->metadata, 'source' => DiscountCodeSource::APP->value];

        // Asked first, because Stripe only reports a duplicate as a general invalid request.
        if ($this->stripe->promotionCodes->all(['code' => $code, 'active' => true, 'limit' => 1], $options)->data !== []) {
            throw new DiscountCodeExistsException($code);
        }

        $coupon = $this->stripe->coupons->create(array_filter([
            'name' => $this->couponName($data->name),
            'percent_off' => $data->percentOff,
            'duration' => 'once',
            'redeem_by' => $expiresAt,
            'metadata' => [...$metadata, ...array_filter(['description' => $data->description])],
        ], fn (mixed $value): bool => $value !== null), $options);

        try {
            $promotionCode = $this->stripe->promotionCodes->create(array_filter([
                'promotion' => ['type' => 'coupon', 'coupon' => $coupon->id],
                'code' => $code,
                'max_redemptions' => $data->type === DiscountCodeType::ONE_TIME ? 1 : null,
                'expires_at' => $expiresAt,
                'metadata' => $metadata,
            ], fn (mixed $value): bool => $value !== null), $options);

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
        } catch (Throwable $exception) {
            // Without its promotion code or its row the coupon is of no use. Deleting it also ends its promotion code.
            rescue(fn () => $this->stripe->coupons->delete($coupon->id, [], $options), report: false);

            throw $exception;
        }
    }

    public function rename(
        PaymentContext $context,
        PaymentDiscountCode $discountCode,
        string $name,
        ?string $description,
    ): PaymentDiscountCode {
        $this->stripe->coupons->update(
            $discountCode->provider_coupon_id,
            [
                'name' => $this->couponName($name),
                // A coupon has no description of its own. An empty value removes the key.
                'metadata' => ['description' => $description ?? ''],
            ],
            ['stripe_account' => $discountCode->provider_account_id],
        );

        $discountCode->update(['name' => $name, 'description' => $description]);

        return $discountCode;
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
        // Stripe accepts a code again once the earlier one is inactive, so the usable one goes first.
        $discountCode = $this->query($context)->whereCode($code)->latest('id')->get()
            ->sortBy(fn (PaymentDiscountCode $discountCode): bool => $discountCode->status !== DiscountCodeStatus::ACTIVE)
            ->first();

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

    public function sync(PaymentContext $context, ?Closure $report = null): void
    {
        $accountId = $context->requireAccount();
        $couponIds = [];

        foreach ($this->promotionCodes($accountId) as $promotionCode) {
            $result = $this->mirror($accountId, $promotionCode, CarbonImmutable::now());
            $coupon = $promotionCode->promotion->coupon;
            $couponIds[] = $coupon instanceof Coupon ? $coupon->id : $coupon;

            if ($report !== null) {
                $report("{$promotionCode->code} ({$promotionCode->id}): {$result}");
            }
        }

        if ($report === null) {
            return;
        }

        $report(count($couponIds) . ' promotion codes found in Stripe.');

        foreach ($this->stripe->coupons->all(['limit' => 100], ['stripe_account' => $accountId])->autoPagingIterator() as $coupon) {
            if (! in_array($coupon->id, $couponIds, true)) {
                $report(($coupon->name ?: $coupon->id) . " ({$coupon->id}): skipped, the coupon has no promotion code");
            }
        }
    }

    public function applyChange(PaymentContext $context, DiscountCodeChangeData $change): void
    {
        $accountId = $context->requireAccount();

        if ($change->isDeleted) {
            $this->query($context)
                ->where('provider_coupon_id', $change->providerCouponId)
                ->whereNull('deleted_at')
                ->update(['deleted_at' => $change->occurredAt->setTimezone(config('app.timezone'))]);

            return;
        }

        $promotionCodes = $change->providerPromotionCodeId === null
            ? $this->promotionCodes($accountId, ['coupon' => $change->providerCouponId])
            : array_filter([$this->findPromotionCode($accountId, $change->providerPromotionCodeId)]);

        foreach ($promotionCodes as $promotionCode) {
            $this->mirror($accountId, $promotionCode, $change->occurredAt);
        }
    }

    /**
     * @param array<string, mixed> $filters
     * @return iterable<PromotionCode>
     */
    private function promotionCodes(string $accountId, array $filters = []): iterable
    {
        return $this->stripe->promotionCodes->all(
            [...$filters, 'limit' => 100, 'expand' => ['data.promotion.coupon.applies_to']],
            ['stripe_account' => $accountId],
        )->autoPagingIterator();
    }

    private function findPromotionCode(string $accountId, string $id): ?PromotionCode
    {
        try {
            return $this->stripe->promotionCodes->retrieve(
                $id,
                ['expand' => ['promotion.coupon.applies_to']],
                ['stripe_account' => $accountId],
            );
        } catch (InvalidRequestException $exception) {
            if ($exception->getHttpStatus() === 404) {
                return null;
            }

            throw $exception;
        }
    }

    /**
     * @return string What happened to the code, for the report of a sync.
     */
    private function mirror(string $accountId, PromotionCode $promotionCode, CarbonImmutable $noticedAt): string
    {
        $keys = ['provider_account_id' => $accountId, 'provider_promotion_code_id' => $promotionCode->id];
        $discountCode = PaymentDiscountCode::query()->where($keys)->first();
        $coupon = $promotionCode->promotion->coupon;
        $noticedAt = $noticedAt->setTimezone(config('app.timezone'));

        if (! $coupon instanceof Coupon || $coupon->isDeleted()) {
            $discountCode?->update(['deleted_at' => $discountCode->deleted_at ?? $noticedAt]);

            return $discountCode === null ? 'skipped, the coupon is deleted' : 'deleted';
        }

        if ($discountCode === null) {
            // The application stores its own codes itself, right after creating them at Stripe.
            $skipReason = $this->isCreatedByApp($promotionCode)
                ? 'created by the application'
                : $this->unsupportedReason($promotionCode, $coupon);

            if ($skipReason !== null) {
                return "skipped, {$skipReason}";
            }

            $discountCode = new PaymentDiscountCode([
                ...$keys,
                'provider' => Provider::STRIPE,
                'source' => DiscountCodeSource::PROVIDER,
            ]);
        }

        if ($discountCode->source === DiscountCodeSource::PROVIDER) {
            $expiresAt = array_filter([$promotionCode->expires_at, $coupon->redeem_by]);

            $discountCode->fill([
                'name' => $coupon->name ?: $promotionCode->code,
                'code' => mb_strtoupper($promotionCode->code),
                'type' => $this->isSingleUse($promotionCode, $coupon) ? DiscountCodeType::ONE_TIME : DiscountCodeType::LONG_TERM,
                'percent_off' => (int) $coupon->percent_off,
                'valid_from' => $this->toDate($promotionCode->created),
                'valid_until' => $expiresAt === [] ? null : $this->toDate(min($expiresAt)),
                'provider_coupon_id' => $coupon->id,
            ]);
        } elseif ($coupon->name && $coupon->name !== $this->couponName($discountCode->name)) {
            $discountCode->fill(['name' => $coupon->name]);
        }

        // A coupon for one use is also used up when another code of it was redeemed.
        $discountCode->fill(['times_redeemed' => $coupon->max_redemptions === 1
            ? max($promotionCode->times_redeemed, $coupon->times_redeemed)
            : $promotionCode->times_redeemed]);

        if ($promotionCode->active) {
            $discountCode->fill(['deactivated_at' => null, 'deactivated_by' => null]);
        } elseif (! $this->isFinished($promotionCode, $coupon)) {
            $discountCode->fill(['deactivated_at' => $discountCode->deactivated_at ?? $noticedAt]);
        }

        $discountCode->save();

        return ($discountCode->wasRecentlyCreated ? 'created' : 'updated') . " as {$discountCode->status->value}";
    }

    private function couponName(string $name): string
    {
        return mb_substr($name, 0, self::COUPON_NAME_MAX_LENGTH);
    }

    private function isSingleUse(PromotionCode $promotionCode, Coupon $coupon): bool
    {
        return $promotionCode->max_redemptions === 1 || $coupon->max_redemptions === 1;
    }

    private function isCreatedByApp(PromotionCode $promotionCode): bool
    {
        return ($promotionCode->metadata['source'] ?? null) === DiscountCodeSource::APP->value;
    }

    /**
     * Why the application could not have created this code, or null when it could: a whole percentage, for one use or
     * without a maximum, and without further conditions.
     */
    private function unsupportedReason(PromotionCode $promotionCode, Coupon $coupon): ?string
    {
        $percentOff = $coupon->percent_off;
        $isLimited = ! $this->isSingleUse($promotionCode, $coupon)
            && ($promotionCode->max_redemptions !== null || $coupon->max_redemptions !== null);

        return match (true) {
            $percentOff === null => 'the discount is not a percentage',
            floor($percentOff) !== (float) $percentOff => 'the discount is not a whole percentage',
            $isLimited => 'it has a maximum of more than one use',
            ($coupon->applies_to->products ?? []) !== [] => 'it only applies to certain products',
            $promotionCode->customer !== null, ($promotionCode->customer_account ?? null) !== null => 'it is for one customer',
            $promotionCode->restrictions->first_time_transaction => 'it is for first orders only',
            $promotionCode->restrictions->minimum_amount !== null => 'it has a minimum amount',
            default => null,
        };
    }

    /**
     * Stripe also turns a code off by itself once it is used up or expired; nobody deactivated it then.
     */
    private function isFinished(PromotionCode $promotionCode, Coupon $coupon): bool
    {
        $now = now()->getTimestamp();

        return ($promotionCode->max_redemptions !== null && $promotionCode->times_redeemed >= $promotionCode->max_redemptions)
            || ($coupon->max_redemptions !== null && $coupon->times_redeemed >= $coupon->max_redemptions)
            || ($promotionCode->expires_at !== null && $promotionCode->expires_at <= $now)
            || ($coupon->redeem_by !== null && $coupon->redeem_by <= $now);
    }

    private function toDate(int $timestamp): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestamp($timestamp, config('app.timezone'))->startOfDay();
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
