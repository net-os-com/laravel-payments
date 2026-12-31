<?php

use Carbon\CarbonImmutable;
use NetOS\Payments\Data\CheckoutLineItemData;
use NetOS\Payments\Data\CreateCheckoutData;
use NetOS\Payments\Enums\CheckoutStatus;
use NetOS\Payments\Enums\TaxBehavior;
use NetOS\Payments\Facades\Payments;

function stripeSession(array $overrides = []): array
{
    return array_replace_recursive([
        'id' => 'cs_test_1', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1',
        'status' => 'open', 'payment_status' => 'unpaid', 'amount_total' => 2400,
        'total_details' => ['amount_discount' => 0, 'amount_tax' => 417],
        'payment_intent' => null, 'invoice' => null, 'customer_details' => null, 'metadata' => ['payment_uuid' => 'p-1'],
    ], $overrides);
}

function checkoutData(array $overrides = []): CreateCheckoutData
{
    return new CreateCheckoutData(
        lineItems: $overrides['lineItems'] ?? [new CheckoutLineItemData('Desk', 2400)],
        currency: 'eur',
        customerEmail: 'guest@example.com',
        successUrl: 'https://app.example/success',
        cancelUrl: 'https://app.example/cancel',
        expiresAt: $overrides['expiresAt'] ?? CarbonImmutable::now()->addMinutes(31),
        providerPromotionCodeId: $overrides['providerPromotionCodeId'] ?? null,
        description: 'Desk booking',
        metadata: ['payment_uuid' => 'p-1'],
        buttonColor: $overrides['buttonColor'] ?? null,
        taxBehavior: $overrides['taxBehavior'] ?? TaxBehavior::INCLUSIVE,
        paymentMethods: $overrides['paymentMethods'] ?? null,
    );
}

beforeEach(function (): void {
    $this->stripe->on('POST /v1/checkout/sessions', stripeSession());
});

it('lets Stripe calculate tax, apply the code and create the invoice on the connected account', function (): void {
    $ctx = $this->context();

    Payments::checkouts($ctx)->create($ctx, checkoutData(['providerPromotionCodeId' => 'promo_1']));

    $request = $this->stripe->last('POST', '/v1/checkout/sessions');
    $params = $request['params'];
    expect($params['invoice_creation']['enabled'])->toBe('true')
        ->and($params['automatic_tax'])->toBe(['enabled' => 'true'])
        ->and($params['line_items'][0]['price_data']['tax_behavior'])->toBe('inclusive')
        ->and($params['discounts'])->toBe([['promotion_code' => 'promo_1']])
        ->and($params['billing_address_collection'])->toBe('required')
        ->and($params['tax_id_collection'])->toBe(['enabled' => 'true'])
        ->and($params['customer_creation'])->toBe('always')
        ->and($params['payment_intent_data']['receipt_email'])->toBe('guest@example.com')
        ->and($params)->not->toHaveKey('allow_promotion_codes')
        ->and($request['headers'])->toContain('Stripe-Account: acct_test');
});

it('passes the color of the pay button', function (): void {
    $ctx = $this->context();

    Payments::checkouts($ctx)->create($ctx, checkoutData(['buttonColor' => '#0A2D51']));

    expect($this->stripe->last('POST', '/v1/checkout/sessions')['params']['branding_settings'])->toBe(['button_color' => '#0A2D51']);
});

it('leaves the pay button to the branding of the account without a color', function (): void {
    $ctx = $this->context();

    Payments::checkouts($ctx)->create($ctx, checkoutData());

    expect($this->stripe->last('POST', '/v1/checkout/sessions')['params'])->not->toHaveKey('branding_settings');
});

it('lets Stripe add the tax to prices without tax', function (): void {
    $ctx = $this->context();

    Payments::checkouts($ctx)->create($ctx, checkoutData(['taxBehavior' => TaxBehavior::EXCLUSIVE]));

    $params = $this->stripe->last('POST', '/v1/checkout/sessions')['params'];

    expect($params['line_items'][0]['price_data']['tax_behavior'])->toBe('exclusive')
        ->and($params['invoice_creation']['invoice_data']['rendering_options'])->toBe(['amount_tax_display' => 'exclude_tax']);
});

it('sends prices including tax by default', function (): void {
    $ctx = $this->context();

    Payments::checkouts($ctx)->create($ctx, checkoutData());

    $params = $this->stripe->last('POST', '/v1/checkout/sessions')['params'];

    expect($params['line_items'][0]['price_data']['tax_behavior'])->toBe('inclusive')
        ->and($params['invoice_creation']['invoice_data']['rendering_options'])->toBe(['amount_tax_display' => 'include_inclusive_tax'])
        ->and($params)->not->toHaveKey('allowed_payment_method_types');
});

it('limits the payment methods', function (): void {
    $ctx = $this->context();

    Payments::checkouts($ctx)->create($ctx, checkoutData(['paymentMethods' => ['card', 'ideal']]));

    expect($this->stripe->last('POST', '/v1/checkout/sessions')['params']['allowed_payment_method_types'])->toBe(['card', 'ideal']);
});

it('refuses an expiry Stripe does not accept', function (int $minutes): void {
    $ctx = $this->context();

    Payments::checkouts($ctx)->create($ctx, checkoutData(['expiresAt' => CarbonImmutable::now()->addMinutes($minutes)]));
})->with([10, 25 * 60])->throws(InvalidArgumentException::class, 'between 30 minutes and 24 hours');

it('maps a paid session with the billing details the customer entered', function (): void {
    $this->stripe->on('GET /v1/checkout/sessions/*', stripeSession([
        'status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_1', 'invoice' => 'in_1',
        'customer_details' => [
            'name' => 'Jane', 'email' => 'jane@example.com', 'business_name' => 'Acme B.V.',
            'address' => ['line1' => 'Street 5', 'line2' => null, 'postal_code' => '1234 AB', 'city' => 'Utrecht', 'country' => 'NL'],
            'tax_ids' => [['type' => 'eu_vat', 'value' => 'NL000099998B57']],
        ],
    ]));
    $ctx = $this->context();

    $checkout = Payments::checkouts($ctx)->fetch($ctx, 'cs_test_1');

    expect($checkout->status)->toBe(CheckoutStatus::PAID)
        ->and($checkout->providerPaymentId)->toBe('pi_1')
        ->and($checkout->providerInvoiceId)->toBe('in_1')
        ->and($checkout->customer?->companyName)->toBe('Acme B.V.')
        ->and($checkout->customer?->city)->toBe('Utrecht')
        ->and($checkout->customer?->taxIdType)->toBe('eu_vat')
        ->and($checkout->customer?->taxIdValue)->toBe('NL000099998B57');
});

it('maps an expired session', function (): void {
    $this->stripe->on('POST /v1/checkout/sessions/*/expire', stripeSession(['status' => 'expired']));
    $ctx = $this->context();

    expect(Payments::checkouts($ctx)->expire($ctx, 'cs_test_1')->status)->toBe(CheckoutStatus::EXPIRED);
});
