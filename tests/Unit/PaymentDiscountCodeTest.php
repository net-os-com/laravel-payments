<?php

use NetOS\Payments\Enums\DiscountCodeStatus;
use NetOS\Payments\Enums\DiscountCodeType;
use NetOS\Payments\Models\PaymentDiscountCode;

it('has one status, and filters on the same one', function (array $attributes, DiscountCodeStatus $status): void {
    $this->travelTo('2026-12-28 12:00:00');
    $code = PaymentDiscountCode::query()->create([
        'name' => 'Code', 'code' => 'CODE', 'type' => DiscountCodeType::LONG_TERM, 'percent_off' => 10, 'valid_from' => '2026-12-01',
        'provider' => 'stripe', 'provider_account_id' => 'acct_test', 'provider_coupon_id' => 'co_1',
        'provider_promotion_code_id' => 'promo_1', ...$attributes,
    ]);

    $matching = array_filter(
        DiscountCodeStatus::cases(),
        fn (DiscountCodeStatus $status): bool => PaymentDiscountCode::query()->whereStatusIn([$status])->exists(),
    );

    expect($code->refresh()->status)->toBe($status)->and(array_values($matching))->toBe([$status]);
})->with([
    'active without an end date' => [[], DiscountCodeStatus::ACTIVE],
    'active on its start and end date' => [['valid_from' => '2026-12-28', 'valid_until' => '2026-12-28'], DiscountCodeStatus::ACTIVE],
    'multi-use that was used' => [['times_redeemed' => 5], DiscountCodeStatus::ACTIVE],
    'not started' => [['valid_from' => '2026-12-29'], DiscountCodeStatus::SCHEDULED],
    'inactive before its start date' => [['valid_from' => '2026-12-29', 'deactivated_at' => '2026-12-27'], DiscountCodeStatus::INACTIVE],
    'ended before inactive' => [['valid_until' => '2026-12-27', 'deactivated_at' => '2026-12-20'], DiscountCodeStatus::EXPIRED],
    'used before ended' => [['type' => DiscountCodeType::ONE_TIME, 'times_redeemed' => 1, 'valid_until' => '2026-12-27'], DiscountCodeStatus::USED],
    'deleted before used' => [['type' => DiscountCodeType::ONE_TIME, 'times_redeemed' => 1, 'deleted_at' => '2026-12-27'], DiscountCodeStatus::DELETED],
]);

it('filters on several statuses, and finds nothing without one', function (): void {
    foreach (['A' => [], 'B' => ['deactivated_at' => now()], 'C' => ['deleted_at' => now()]] as $code => $attributes) {
        PaymentDiscountCode::query()->create([
            'name' => $code, 'code' => $code, 'type' => DiscountCodeType::LONG_TERM, 'percent_off' => 10, 'valid_from' => today(),
            'provider' => 'stripe', 'provider_account_id' => 'acct_test', 'provider_coupon_id' => $code,
            'provider_promotion_code_id' => $code, ...$attributes,
        ]);
    }

    expect(PaymentDiscountCode::query()->whereStatusIn([DiscountCodeStatus::ACTIVE, DiscountCodeStatus::DELETED])->pluck('code')->all())->toBe(['A', 'C'])
        ->and(PaymentDiscountCode::query()->whereStatusIn([])->count())->toBe(0);
});
