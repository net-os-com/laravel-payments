<?php

use NetOS\Payments\Exceptions\AccountNotConnectedException;

it('keeps the provider when the account changes', function (): void {
    $context = $this->context()->withAccount('acct_other');

    expect($context->providerAccountId)->toBe('acct_other')
        ->and($context->provider)->toBe($this->context()->provider);
});

it('requires a connected account for provider calls', function (): void {
    $this->context(accountId: null)->requireAccount();
})->throws(AccountNotConnectedException::class);
