<?php

use NetOS\Payments\Actions\SyncPaymentAccountAction;
use NetOS\Payments\Data\AccountConfigurationData;
use NetOS\Payments\Enums\PaymentAccountStatus;
use NetOS\Payments\Models\PaymentAccount;
use NetOS\Payments\Tests\Support\FakeStripe;

function fakeSyncedStripeAccount(FakeStripe $stripe): void
{
    $stripe->on('GET /v2/core/accounts/acct_test', [
        'id' => 'acct_test', 'object' => 'v2.core.account', 'display_name' => 'Operator', 'contact_email' => 'ops@example.com',
        'configuration' => ['merchant' => ['capabilities' => ['card_payments' => ['status' => 'active']]]],
        'defaults' => ['locales' => [], 'currency' => 'eur'],
    ]);
    $stripe->on('GET /v1/tax/settings', ['object' => 'tax.settings', 'status' => 'active']);
    $stripe->on('GET /v1/tax/registrations', ['object' => 'list', 'url' => '/v1/tax/registrations', 'has_more' => false, 'data' => [
        ['id' => 'taxreg_1', 'object' => 'tax.registration', 'country' => 'NL', 'status' => 'active'],
    ]]);
    $stripe->on('GET /v1/accounts/acct_test', ['id' => 'acct_test', 'object' => 'account']);
}

function paymentAccount(array $attributes = []): PaymentAccount
{
    return PaymentAccount::query()->create([
        'owner_type' => 'tenant',
        'owner_id' => 'tenant-1',
        'provider' => 'stripe',
        'provider_account_id' => 'acct_test',
        'status' => PaymentAccountStatus::ONBOARDING,
        ...$attributes,
    ]);
}

it('stores the configuration of the account', function (): void {
    fakeSyncedStripeAccount($this->stripe);
    $account = paymentAccount();

    SyncPaymentAccountAction::make()->handle($account);

    $configuration = $account->fresh()->configuration;
    expect($configuration)->toBeInstanceOf(AccountConfigurationData::class)
        ->and($configuration->taxStatus)->toBe('active')
        ->and($configuration->taxRegistrationCountries)->toBe(['NL']);
});

it('reads a stored configuration with empty lists when the app always validates data', function (): void {
    config(['data.validation_strategy' => 'always']);
    fakeSyncedStripeAccount($this->stripe);
    $account = paymentAccount();

    SyncPaymentAccountAction::make()->handle($account);

    expect($account->fresh()->configuration->locales)->toBe([]);
});

it('has no configuration before the first sync', function (): void {
    expect(paymentAccount()->fresh()->configuration)->toBeNull();
});

it('keeps the metadata of the app', function (): void {
    fakeSyncedStripeAccount($this->stripe);
    $account = paymentAccount(['metadata' => ['receipts_confirmed_at' => '2026-12-18T12:00:00+00:00']]);

    SyncPaymentAccountAction::make()->handle($account);

    expect($account->fresh()->metadata)->toBe(['receipts_confirmed_at' => '2026-12-18T12:00:00+00:00']);
});
