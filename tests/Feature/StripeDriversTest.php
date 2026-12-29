<?php

use Carbon\CarbonImmutable;
use NetOS\Payments\Data\CreateDiscountCodeData;
use NetOS\Payments\Enums\DiscountCodeStatus;
use NetOS\Payments\Enums\DiscountCodeType;
use NetOS\Payments\Exceptions\DiscountCodeExistsException;
use NetOS\Payments\Facades\Payments;
use NetOS\Payments\Models\PaymentDiscountCode;
use Stripe\Exception\InvalidRequestException;

function stripeInvoice(array $overrides = []): array
{
    return array_replace([
        'id' => 'in_1', 'object' => 'invoice', 'number' => 'ABC-0001', 'status' => 'paid', 'total' => 2400,
        'post_payment_credit_notes_amount' => 0, 'hosted_invoice_url' => 'https://invoice.stripe.com/i/1',
        'invoice_pdf' => 'https://pay.stripe.com/invoice/1/pdf', 'customer_email' => 'guest@example.com',
        'metadata' => ['payment_uuid' => 'p-1'],
    ], $overrides);
}

it('reports a Stripe invoice as credited once credit notes exist', function (int $credited, string $status): void {
    $this->stripe->on('GET /v1/invoices/in_1', stripeInvoice(['post_payment_credit_notes_amount' => $credited]));
    $ctx = $this->context();

    expect(Payments::invoices()->find($ctx, 'in_1')->status)->toBe($status);
})->with([[0, 'paid'], [1000, 'partially_credited'], [2400, 'credited']]);

it('creates a Stripe code as coupon plus promotion code and mirrors it', function (): void {
    $this->stripe->on('GET /v1/promotion_codes', ['object' => 'list', 'url' => '/v1/promotion_codes', 'has_more' => false, 'data' => []]);
    $this->stripe->on('POST /v1/coupons', ['id' => 'co_1', 'object' => 'coupon']);
    $this->stripe->on('POST /v1/promotion_codes', ['id' => 'promo_1', 'object' => 'promotion_code', 'times_redeemed' => 0]);
    $ctx = $this->context();

    $code = Payments::discounts()->create($ctx, new CreateDiscountCodeData(
        DiscountCodeType::ONE_TIME, 'Welcome', 'For new guests', 'welcome', 20, CarbonImmutable::today(), null,
    ));

    expect($this->stripe->last('POST', '/v1/promotion_codes')['params'])->toMatchArray([
        'code' => 'WELCOME', 'max_redemptions' => 1, 'metadata' => ['source' => 'app'],
    ])
        ->and($this->stripe->last('POST', '/v1/coupons')['params']['metadata'])->toBe(['source' => 'app', 'description' => 'For new guests'])
        ->and($code->provider_promotion_code_id)->toBe('promo_1')
        ->and($code->provider_account_id)->toBe('acct_test');
});

it('removes the coupon again when the promotion code can not be created', function (): void {
    $this->stripe->on('GET /v1/promotion_codes', ['object' => 'list', 'url' => '/v1/promotion_codes', 'has_more' => false, 'data' => []]);
    $this->stripe->on('POST /v1/coupons', ['id' => 'co_1', 'object' => 'coupon']);
    $this->stripe->on('POST /v1/promotion_codes', ['error' => ['type' => 'invalid_request_error', 'message' => 'Code exists']], 400);
    $this->stripe->on('DELETE /v1/coupons/co_1', ['id' => 'co_1', 'object' => 'coupon', 'deleted' => true]);
    $ctx = $this->context();

    expect(fn () => Payments::discounts()->create($ctx, new CreateDiscountCodeData(
        DiscountCodeType::ONE_TIME, 'Welcome', null, 'welcome', 20, CarbonImmutable::today(), null,
    )))->toThrow(InvalidRequestException::class);

    expect($this->stripe->count('DELETE', '/v1/coupons/co_1'))->toBe(1)
        ->and(PaymentDiscountCode::query()->count())->toBe(0);
});

it('removes the coupon again when the code can not be stored', function (): void {
    $this->stripe->on('GET /v1/promotion_codes', ['object' => 'list', 'url' => '/v1/promotion_codes', 'has_more' => false, 'data' => []]);
    $this->stripe->on('POST /v1/coupons', ['id' => 'co_1', 'object' => 'coupon']);
    $this->stripe->on('POST /v1/promotion_codes', ['id' => 'promo_1', 'object' => 'promotion_code', 'times_redeemed' => 0]);
    $this->stripe->on('DELETE /v1/coupons/co_1', ['id' => 'co_1', 'object' => 'coupon', 'deleted' => true]);
    PaymentDiscountCode::creating(fn () => throw new RuntimeException('The database is down'));

    expect(fn () => Payments::discounts()->create($this->context(), new CreateDiscountCodeData(
        DiscountCodeType::ONE_TIME, 'Welcome', null, 'welcome', 20, CarbonImmutable::today(), null,
    )))->toThrow(RuntimeException::class, 'The database is down');

    expect($this->stripe->count('DELETE', '/v1/coupons/co_1'))->toBe(1);
});

it('refuses a code that is already active on the account, before creating anything', function (): void {
    $this->stripe->on('GET /v1/promotion_codes', [
        'object' => 'list', 'url' => '/v1/promotion_codes', 'has_more' => false, 'data' => [['id' => 'promo_1', 'object' => 'promotion_code']],
    ]);

    expect(fn () => Payments::discounts()->create($this->context(), new CreateDiscountCodeData(
        DiscountCodeType::ONE_TIME, 'Welcome', null, 'welcome', 20, CarbonImmutable::today(), null,
    )))->toThrow(DiscountCodeExistsException::class);

    expect($this->stripe->last('GET', '/v1/promotion_codes')['params'])->toMatchArray(['code' => 'WELCOME'])
        ->and($this->stripe->count('POST', '/v1/coupons'))->toBe(0);
});

it('renames a code on its coupon and in the mirror', function (?string $description, string $metadata): void {
    $this->stripe->on('POST /v1/coupons/co_1', ['id' => 'co_1', 'object' => 'coupon']);
    $code = PaymentDiscountCode::query()->create([
        'name' => 'Old', 'description' => 'Old description', 'code' => 'WELCOME', 'type' => DiscountCodeType::LONG_TERM,
        'percent_off' => 10, 'valid_from' => CarbonImmutable::today(), 'provider' => 'stripe', 'provider_account_id' => 'acct_test',
        'provider_coupon_id' => 'co_1', 'provider_promotion_code_id' => 'promo_1',
    ]);

    Payments::discounts()->rename($this->context(), $code, str_repeat('n', 45), $description);

    expect($this->stripe->last('POST', '/v1/coupons/co_1')['params'])
        ->toMatchArray(['name' => str_repeat('n', 40), 'metadata' => ['description' => $metadata]]);
    $this->assertDatabaseHas('payment_discount_codes', ['id' => $code->id, 'name' => str_repeat('n', 45), 'description' => $description]);
})->with([
    'with a description' => ['New description', 'New description'],
    'without a description' => [null, ''],
]);

it('keeps the name in the mirror when Stripe refuses it', function (): void {
    $this->stripe->on('POST /v1/coupons/co_1', ['error' => ['type' => 'invalid_request_error', 'message' => 'Refused']], 400);
    $code = PaymentDiscountCode::query()->create([
        'name' => 'Old', 'code' => 'WELCOME', 'type' => DiscountCodeType::LONG_TERM, 'percent_off' => 10,
        'valid_from' => CarbonImmutable::today(), 'provider' => 'stripe', 'provider_account_id' => 'acct_test',
        'provider_coupon_id' => 'co_1', 'provider_promotion_code_id' => 'promo_1',
    ]);

    expect(fn () => Payments::discounts()->rename($this->context(), $code, 'New', null))->toThrow(InvalidRequestException::class);

    $this->assertDatabaseHas('payment_discount_codes', ['id' => $code->id, 'name' => 'Old']);
});

it('has the new status right after turning a code off and on', function (): void {
    $this->stripe->on('POST /v1/promotion_codes/promo_1', ['id' => 'promo_1', 'object' => 'promotion_code', 'times_redeemed' => 2]);
    $code = PaymentDiscountCode::query()->create([
        'name' => 'Welcome', 'code' => 'WELCOME', 'type' => DiscountCodeType::LONG_TERM, 'percent_off' => 10,
        'valid_from' => CarbonImmutable::today(), 'provider' => 'stripe', 'provider_account_id' => 'acct_test',
        'provider_coupon_id' => 'co_1', 'provider_promotion_code_id' => 'promo_1',
    ]);
    expect($code->status)->toBe(DiscountCodeStatus::ACTIVE);

    Payments::discounts()->setActive($this->context(), $code, false, 7);
    expect($code->status)->toBe(DiscountCodeStatus::INACTIVE)
        ->and($code->deactivated_by)->toBe(7)
        ->and($code->times_redeemed)->toBe(2);

    Payments::discounts()->setActive($this->context(), $code, true, 7);
    expect($code->status)->toBe(DiscountCodeStatus::ACTIVE)->and($code->deactivated_by)->toBeNull();
});

it('only validates Stripe codes of the connected account', function (): void {
    PaymentDiscountCode::query()->create([
        'name' => 'Old', 'code' => 'OLD', 'type' => DiscountCodeType::LONG_TERM, 'percent_off' => 10,
        'valid_from' => CarbonImmutable::today(), 'provider' => 'stripe', 'provider_account_id' => 'acct_previous',
        'provider_coupon_id' => 'co_old', 'provider_promotion_code_id' => 'promo_old',
    ]);
    $ctx = $this->context();

    expect(Payments::discounts()->validate($ctx, 'OLD')->reason)->toBe('This code does not exist.');
});

it('opens the test dashboard for secret and restricted test keys', function (string $key, string $url): void {
    config(['payments.stripe.secret' => $key]);
    app()->forgetInstance(Stripe\StripeClient::class);
    app()->forgetInstance(NetOS\Payments\Managers\AccountManager::class);
    app()->forgetInstance(NetOS\Payments\Payments::class);
    NetOS\Payments\Facades\Payments::clearResolvedInstances();
    $ctx = $this->context();

    expect(Payments::accounts($ctx)->dashboardUrl($ctx))->toBe($url);
})->with([
    ['sk_test_1', 'https://dashboard.stripe.com/test/dashboard'],
    ['rk_test_1', 'https://dashboard.stripe.com/test/dashboard'],
    ['sk_live_1', 'https://dashboard.stripe.com/dashboard'],
]);

it('opens a page of the dashboard', function (): void {
    $ctx = $this->context();

    expect(Payments::accounts($ctx)->dashboardUrl($ctx, 'settings/tax'))->toBe('https://dashboard.stripe.com/test/settings/tax');
});

it('refuses to upload a logo from a URL', function (): void {
    $ctx = $this->context();

    Payments::accounts($ctx)->updateBranding($ctx, new NetOS\Payments\Data\BrandingData(logoPath: 'https://example.com/logo.png'));
})->throws(RuntimeException::class, 'The logo must be a readable local file.');

it('lets an app replace a driver through the manager', function (): void {
    $fake = Mockery::mock(NetOS\Payments\Contracts\ProvidesInvoices::class);
    app(NetOS\Payments\Managers\InvoiceManager::class)->extend('local', fn () => $fake);
    config()->set('payments.drivers.invoices', 'local');

    expect(Payments::invoices())->toBe($fake);
});

it('reads account requirements without a minimum deadline', function (): void {
    $this->stripe->on('GET /v2/core/accounts/acct_test', [
        'id' => 'acct_test', 'object' => 'v2.core.account', 'display_name' => 'Operator', 'contact_email' => 'ops@example.com',
        'configuration' => ['merchant' => ['capabilities' => ['card_payments' => ['status' => 'active']]]],
        'requirements' => ['entries' => [
            ['awaiting_action_from' => 'user', 'description' => 'Add a bank account', 'minimum_deadline' => null],
            ['awaiting_action_from' => 'user', 'description' => 'Verify identity', 'minimum_deadline' => ['status' => 'currently_due']],
        ]],
    ]);
    $ctx = $this->context();

    $account = Payments::accounts($ctx)->retrieve($ctx);

    expect($account->requirementsDue)->toBe(['Verify identity'])
        ->and($account->capabilities['payments'])->toBe('active');
});

it('reads the Stripe Tax status and the countries of active registrations on every page', function (): void {
    $this->stripe->on('GET /v2/core/accounts/acct_test', [
        'id' => 'acct_test', 'object' => 'v2.core.account', 'display_name' => 'Operator',
        'defaults' => ['locales' => ['nl'], 'currency' => 'eur'],
    ]);
    $this->stripe->on('GET /v1/tax/settings', ['object' => 'tax.settings', 'status' => 'active']);
    $this->stripe->on('GET /v1/tax/registrations', ['object' => 'list', 'url' => '/v1/tax/registrations', 'has_more' => true, 'data' => [
        ['id' => 'taxreg_1', 'object' => 'tax.registration', 'country' => 'NL', 'status' => 'active'],
    ]]);
    $this->stripe->on('GET /v1/tax/registrations', ['object' => 'list', 'url' => '/v1/tax/registrations', 'has_more' => false, 'data' => [
        ['id' => 'taxreg_2', 'object' => 'tax.registration', 'country' => 'be', 'status' => 'active'],
    ]]);
    $this->stripe->on('GET /v1/accounts/acct_test', ['id' => 'acct_test', 'object' => 'account']);
    $ctx = $this->context();

    $configuration = Payments::accounts($ctx)->configuration($ctx);

    expect($configuration->taxStatus)->toBe('active')
        ->and($configuration->taxRegistrationCountries)->toBe(['NL', 'BE'])
        ->and($this->stripe->last('GET', '/v1/tax/registrations')['params']['status'])->toBe('active')
        ->and($this->stripe->last('GET', '/v1/tax/settings')['headers'])->toContain('Stripe-Account: acct_test');
});

it('reads the head office address, the support address and the default tax id of the invoices', function (): void {
    $this->stripe->on('GET /v2/core/accounts/acct_test', [
        'id' => 'acct_test', 'object' => 'v2.core.account', 'display_name' => 'Operator',
        'configuration' => ['merchant' => ['support' => ['email' => 'help@example.com', 'address' => ['line1' => 'Keizersgracht 1']]]],
    ]);
    $this->stripe->on('GET /v1/tax/settings', [
        'object' => 'tax.settings', 'status' => 'active', 'head_office' => ['address' => ['line1' => 'Herengracht 1', 'country' => 'NL']],
    ]);
    $this->stripe->on('GET /v1/tax/registrations', ['object' => 'list', 'url' => '/v1/tax/registrations', 'has_more' => false, 'data' => []]);
    $this->stripe->on('GET /v1/accounts/acct_test', [
        'id' => 'acct_test', 'object' => 'account', 'settings' => ['invoices' => ['default_account_tax_ids' => ['atxi_1']]],
    ]);
    $ctx = $this->context();

    $configuration = Payments::accounts($ctx)->configuration($ctx);

    expect($configuration->hasHeadOfficeAddress)->toBeTrue()
        ->and($configuration->hasSupportAddress)->toBeTrue()
        ->and($configuration->hasDefaultTaxId)->toBeTrue();
});

it('reports a missing head office address, support address and default tax id', function (): void {
    $this->stripe->on('GET /v2/core/accounts/acct_test', ['id' => 'acct_test', 'object' => 'v2.core.account', 'display_name' => 'Operator']);
    $this->stripe->on('GET /v1/tax/settings', ['object' => 'tax.settings', 'status' => 'pending', 'head_office' => null]);
    $this->stripe->on('GET /v1/tax/registrations', ['object' => 'list', 'url' => '/v1/tax/registrations', 'has_more' => false, 'data' => []]);
    $this->stripe->on('GET /v1/accounts/acct_test', [
        'id' => 'acct_test', 'object' => 'account', 'settings' => ['invoices' => ['default_account_tax_ids' => []]],
    ]);
    $ctx = $this->context();

    $configuration = Payments::accounts($ctx)->configuration($ctx);

    expect($configuration->hasHeadOfficeAddress)->toBeFalse()
        ->and($configuration->hasSupportAddress)->toBeFalse()
        ->and($configuration->hasDefaultTaxId)->toBeFalse();
});
