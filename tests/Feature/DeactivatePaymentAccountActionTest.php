<?php

use Illuminate\Support\Facades\Event;
use NetOS\Payments\Actions\DeactivatePaymentAccountAction;
use NetOS\Payments\Enums\PaymentAccountStatus;
use NetOS\Payments\Events\PaymentAccountUpdated;
use NetOS\Payments\Models\PaymentAccount;

function activePaymentAccount(): PaymentAccount
{
    return PaymentAccount::query()->create([
        'owner_type' => 'tenant',
        'owner_id' => 'tenant-1',
        'provider' => 'stripe',
        'provider_account_id' => 'acct_test',
        'status' => PaymentAccountStatus::ACTIVE,
    ]);
}

it('deactivates an account and announces it', function (): void {
    Event::fake([PaymentAccountUpdated::class]);
    $this->freezeSecond();
    $account = activePaymentAccount();

    DeactivatePaymentAccountAction::make()->handle($account);

    $this->assertDatabaseHas('payment_accounts', [
        'id' => $account->id,
        'status' => 'deactivated',
        'deactivated_at' => now()->toDateTimeString(),
    ]);
    Event::assertDispatched(PaymentAccountUpdated::class, fn (PaymentAccountUpdated $updated): bool => $updated->account->is($account));
    expect($this->stripe->requests)->toBeEmpty();
});

it('leaves an account that is already deactivated as it is', function (): void {
    Event::fake([PaymentAccountUpdated::class]);
    $this->freezeSecond();
    $account = activePaymentAccount();
    $account->update(['status' => PaymentAccountStatus::DEACTIVATED, 'deactivated_at' => now()->subDay()]);

    DeactivatePaymentAccountAction::make()->handle($account);

    $this->assertDatabaseHas('payment_accounts', [
        'id' => $account->id,
        'deactivated_at' => now()->subDay()->toDateTimeString(),
    ]);
    Event::assertNotDispatched(PaymentAccountUpdated::class);
});
