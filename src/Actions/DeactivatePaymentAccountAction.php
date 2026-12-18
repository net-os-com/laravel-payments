<?php

namespace NetOS\Payments\Actions;

use Lorisleiva\Actions\Concerns\AsAction;
use NetOS\Payments\Enums\PaymentAccountStatus;
use NetOS\Payments\Events\PaymentAccountUpdated;
use NetOS\Payments\Models\PaymentAccount;

/**
 * Stops using an account, so it is no longer current for its owner. The account keeps existing at the provider.
 */
class DeactivatePaymentAccountAction
{
    use AsAction;

    public function handle(PaymentAccount $account): PaymentAccount
    {
        if ($account->deactivated_at !== null) {
            return $account;
        }

        $account->update([
            'status' => PaymentAccountStatus::DEACTIVATED,
            'deactivated_at' => now(),
        ]);

        PaymentAccountUpdated::dispatch($account);

        return $account;
    }
}
