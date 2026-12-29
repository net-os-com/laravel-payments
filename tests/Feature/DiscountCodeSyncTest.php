<?php

use Carbon\CarbonImmutable;
use NetOS\Payments\Data\DiscountCodeChangeData;
use NetOS\Payments\Enums\DiscountCodeSource;
use NetOS\Payments\Enums\DiscountCodeStatus;
use NetOS\Payments\Enums\DiscountCodeType;
use NetOS\Payments\Facades\Payments;
use NetOS\Payments\Models\PaymentDiscountCode;

beforeEach(function (): void {
    $this->travelTo('2026-12-28 12:00:00');
});

/**
 * @param array<string, mixed> $promotionCode
 * @param array<string, mixed> $coupon
 * @return array<string, mixed>
 */
function stripePromotionCode(array $promotionCode = [], array $coupon = []): array
{
    return [
        'id' => 'promo_1', 'object' => 'promotion_code', 'code' => 'Spring25', 'active' => true,
        'created' => CarbonImmutable::parse('2026-12-20 10:00')->getTimestamp(), 'expires_at' => null, 'max_redemptions' => null,
        'times_redeemed' => 0, 'customer' => null, 'customer_account' => null, 'metadata' => [],
        'restrictions' => ['first_time_transaction' => false, 'minimum_amount' => null],
        'promotion' => ['type' => 'coupon', 'coupon' => [
            'id' => 'co_1', 'object' => 'coupon', 'name' => 'Spring offer', 'percent_off' => 25.0, 'max_redemptions' => null,
            'times_redeemed' => 0, 'redeem_by' => null, ...$coupon,
        ]],
        ...$promotionCode,
    ];
}

/**
 * @param array<string, mixed> $attributes
 */
function mirroredCode(array $attributes = []): PaymentDiscountCode
{
    return PaymentDiscountCode::query()->create([
        'name' => 'Spring offer', 'code' => 'SPRING25', 'type' => DiscountCodeType::LONG_TERM, 'percent_off' => 25,
        'valid_from' => '2026-12-20', 'provider' => 'stripe', 'provider_account_id' => 'acct_test',
        'provider_coupon_id' => 'co_1', 'provider_promotion_code_id' => 'promo_1', ...$attributes,
    ]);
}

function promotionCodeChange(string $occurredAt = '2026-12-27 09:00:00'): DiscountCodeChangeData
{
    return new DiscountCodeChangeData(null, 'promo_1', false, CarbonImmutable::parse($occurredAt));
}

it('stores a code that was created in Stripe', function (): void {
    $this->stripe->on('GET /v1/promotion_codes/promo_1', stripePromotionCode(['times_redeemed' => 3]));

    Payments::discounts()->applyChange($this->context(), promotionCodeChange());

    $this->assertDatabaseHas('payment_discount_codes', [
        'provider_account_id' => 'acct_test',
        'provider_promotion_code_id' => 'promo_1',
        'provider_coupon_id' => 'co_1',
        'source' => DiscountCodeSource::PROVIDER->value,
        'name' => 'Spring offer',
        'code' => 'SPRING25',
        'type' => DiscountCodeType::LONG_TERM->value,
        'percent_off' => 25,
        'times_redeemed' => 3,
        'valid_until' => null,
        'deactivated_at' => null,
    ]);
    expect(PaymentDiscountCode::query()->sole()->valid_from->toDateString())->toBe('2026-12-20');
});

it('uses the earliest expiry of the coupon and the promotion code', function (?string $expiresAt, ?string $redeemBy, string $validUntil): void {
    $timestamp = fn (?string $date): ?int => $date === null ? null : CarbonImmutable::parse($date)->endOfDay()->getTimestamp();
    $this->stripe->on('GET /v1/promotion_codes/promo_1', stripePromotionCode(
        ['expires_at' => $timestamp($expiresAt)],
        ['redeem_by' => $timestamp($redeemBy)],
    ));

    Payments::discounts()->applyChange($this->context(), promotionCodeChange());

    expect(PaymentDiscountCode::query()->sole()->valid_until->toDateString())->toBe($validUntil);
})->with([
    'only the code' => ['2027-01-31', null, '2027-01-31'],
    'only the coupon' => [null, '2027-02-28', '2027-02-28'],
    'both' => ['2027-01-31', '2027-01-15', '2027-01-15'],
]);

it('sees a maximum of one use on the code or the coupon as single-use', function (array $promotionCode, array $coupon): void {
    $this->stripe->on('GET /v1/promotion_codes/promo_1', stripePromotionCode($promotionCode, $coupon));

    Payments::discounts()->applyChange($this->context(), promotionCodeChange());

    expect(PaymentDiscountCode::query()->sole()->type)->toBe(DiscountCodeType::ONE_TIME);
})->with([
    'on the code' => [['max_redemptions' => 1], []],
    'on the coupon' => [[], ['max_redemptions' => 1]],
]);

it('sees a single-use coupon that was redeemed with another code as used', function (): void {
    $this->stripe->on('GET /v1/promotion_codes/promo_1', stripePromotionCode(
        ['active' => false],
        ['max_redemptions' => 1, 'times_redeemed' => 1],
    ));

    Payments::discounts()->applyChange($this->context(), promotionCodeChange());

    expect(PaymentDiscountCode::query()->sole()->status)->toBe(DiscountCodeStatus::USED);
});

it('leaves out codes the application could not have created', function (array $promotionCode, array $coupon, string $reason): void {
    $this->stripe->on('GET /v1/promotion_codes', [
        'object' => 'list', 'url' => '/v1/promotion_codes', 'has_more' => false, 'data' => [stripePromotionCode($promotionCode, $coupon)],
    ]);
    $this->stripe->on('GET /v1/coupons', ['object' => 'list', 'url' => '/v1/coupons', 'has_more' => false, 'data' => []]);
    $lines = [];

    Payments::discounts()->sync($this->context(), function (string $line) use (&$lines): void {
        $lines[] = $line;
    });

    expect(PaymentDiscountCode::query()->count())->toBe(0)
        ->and($lines[0])->toBe("Spring25 (promo_1): skipped, {$reason}");
})->with([
    'fixed amount' => [[], ['percent_off' => null, 'amount_off' => 500], 'the discount is not a percentage'],
    'part of a percentage' => [[], ['percent_off' => 12.5], 'the discount is not a whole percentage'],
    'more uses on the code' => [['max_redemptions' => 5], [], 'it has a maximum of more than one use'],
    'more uses on the coupon' => [[], ['max_redemptions' => 2], 'it has a maximum of more than one use'],
    'products' => [[], ['applies_to' => ['products' => ['prod_1']]], 'it only applies to certain products'],
    'customer' => [['customer' => 'cus_1'], [], 'it is for one customer'],
    'first order' => [['restrictions' => ['first_time_transaction' => true, 'minimum_amount' => null]], [], 'it is for first orders only'],
    'minimum amount' => [['restrictions' => ['first_time_transaction' => false, 'minimum_amount' => 1000]], [], 'it has a minimum amount'],
    'own code without a row yet' => [['metadata' => ['source' => 'app']], [], 'created by the application'],
]);

it('sets the deactivation date once and clears it when the code is active again', function (): void {
    $code = mirroredCode(['source' => DiscountCodeSource::PROVIDER]);
    $this->stripe->on('GET /v1/promotion_codes/promo_1', stripePromotionCode(['active' => false]));
    $this->stripe->on('GET /v1/promotion_codes/promo_1', stripePromotionCode(['active' => false]));
    $this->stripe->on('GET /v1/promotion_codes/promo_1', stripePromotionCode());

    Payments::discounts()->applyChange($this->context(), promotionCodeChange('2026-12-25 08:00:00'));
    Payments::discounts()->applyChange($this->context(), promotionCodeChange('2026-12-26 08:00:00'));
    expect($code->refresh()->deactivated_at->toDateTimeString())->toBe('2026-12-25 08:00:00')
        ->and($code->status)->toBe(DiscountCodeStatus::INACTIVE);

    Payments::discounts()->applyChange($this->context(), promotionCodeChange());
    expect($code->refresh()->deactivated_at)->toBeNull();
});

it('does not see a code that Stripe turned off by itself as deactivated', function (array $promotionCode, DiscountCodeStatus $status): void {
    $this->stripe->on('GET /v1/promotion_codes/promo_1', stripePromotionCode(['active' => false, ...$promotionCode]));

    Payments::discounts()->applyChange($this->context(), promotionCodeChange());

    $code = PaymentDiscountCode::query()->sole();
    expect($code->deactivated_at)->toBeNull()->and($code->status)->toBe($status);
})->with([
    'used up' => [['max_redemptions' => 1, 'times_redeemed' => 1], DiscountCodeStatus::USED],
    'expired' => [fn (): array => ['expires_at' => CarbonImmutable::parse('2026-12-27')->endOfDay()->getTimestamp()], DiscountCodeStatus::EXPIRED],
]);

it('only copies the name and usage of a code the application created', function (): void {
    mirroredCode(['name' => 'Own name', 'description' => 'Own description', 'valid_from' => '2027-01-01']);
    $this->stripe->on('GET /v1/promotion_codes/promo_1', stripePromotionCode(['times_redeemed' => 7, 'metadata' => ['source' => 'app']]));

    Payments::discounts()->applyChange($this->context(), promotionCodeChange());

    $code = PaymentDiscountCode::query()->sole();
    expect($code->name)->toBe('Spring offer')
        ->and($code->description)->toBe('Own description')
        ->and($code->valid_from->toDateString())->toBe('2027-01-01')
        ->and($code->source)->toBe(DiscountCodeSource::APP)
        ->and($code->times_redeemed)->toBe(7);
});

it('keeps the name of a code the application created when Stripe has no other one', function (string $name, ?string $couponName): void {
    mirroredCode(['name' => $name]);
    $this->stripe->on('GET /v1/promotion_codes/promo_1', stripePromotionCode(['metadata' => ['source' => 'app']], ['name' => $couponName]));

    Payments::discounts()->applyChange($this->context(), promotionCodeChange());

    expect(PaymentDiscountCode::query()->sole()->name)->toBe($name);
})->with([
    'shortened for Stripe' => [str_repeat('n', 45), str_repeat('n', 40)],
    'removed in Stripe' => ['Own name', null],
]);

it('updates every code of a changed coupon', function (DiscountCodeSource $source): void {
    mirroredCode(['source' => $source]);
    $this->stripe->on('GET /v1/promotion_codes', [
        'object' => 'list', 'url' => '/v1/promotion_codes', 'has_more' => false,
        'data' => [stripePromotionCode([], ['name' => 'Renamed'])],
    ]);

    Payments::discounts()->applyChange($this->context(), new DiscountCodeChangeData('co_1', null, false, CarbonImmutable::now()));

    expect(PaymentDiscountCode::query()->sole()->name)->toBe('Renamed')
        ->and($this->stripe->last('GET', '/v1/promotion_codes')['params']['coupon'])->toBe('co_1');
})->with(DiscountCodeSource::cases());

it('marks the codes of a deleted coupon as deleted, on the same account only', function (): void {
    $code = mirroredCode();
    $otherAccount = mirroredCode(['provider_account_id' => 'acct_other']);

    Payments::discounts()->applyChange($this->context(), new DiscountCodeChangeData('co_1', null, true, CarbonImmutable::parse('2026-12-27 09:00:00')));

    expect($code->refresh()->deleted_at->toDateTimeString())->toBe('2026-12-27 09:00:00')
        ->and($code->status)->toBe(DiscountCodeStatus::DELETED)
        ->and($otherAccount->refresh()->deleted_at)->toBeNull();
});

it('ignores a change of a code that is gone from Stripe', function (): void {
    $this->stripe->on('GET /v1/promotion_codes/promo_1', ['error' => ['type' => 'invalid_request_error', 'message' => 'No such promotion code']], 404);

    Payments::discounts()->applyChange($this->context(), promotionCodeChange());

    expect(PaymentDiscountCode::query()->count())->toBe(0);
});

it('keeps codes with the same text apart and leaves rows Stripe does not mention alone', function (): void {
    mirroredCode(['provider_promotion_code_id' => 'promo_old', 'deactivated_at' => now()]);
    $this->stripe->on('GET /v1/promotion_codes', [
        'object' => 'list', 'url' => '/v1/promotion_codes', 'has_more' => false, 'data' => [stripePromotionCode()],
    ]);

    Payments::discounts()->sync($this->context());

    expect(PaymentDiscountCode::query()->where('code', 'SPRING25')->whereNull('deleted_at')->count())->toBe(2)
        ->and(Payments::discounts()->validate($this->context(), 'spring25')->discountCode->provider_promotion_code_id)->toBe('promo_1');
});

it('reports coupons without a promotion code', function (): void {
    $this->stripe->on('GET /v1/promotion_codes', [
        'object' => 'list', 'url' => '/v1/promotion_codes', 'has_more' => false, 'data' => [stripePromotionCode()],
    ]);
    $this->stripe->on('GET /v1/coupons', [
        'object' => 'list', 'url' => '/v1/coupons', 'has_more' => false,
        'data' => [['id' => 'co_1', 'object' => 'coupon', 'name' => 'Spring offer'], ['id' => 'co_2', 'object' => 'coupon', 'name' => null]],
    ]);
    $lines = [];

    Payments::discounts()->sync($this->context(), function (string $line) use (&$lines): void {
        $lines[] = $line;
    });

    expect($lines)->toBe([
        'Spring25 (promo_1): created as active',
        '1 promotion codes found in Stripe.',
        'co_2 (co_2): skipped, the coupon has no promotion code',
    ]);
});
