<?php

namespace NetOS\Payments;

use NetOS\Payments\Enums\Provider;
use NetOS\Payments\Exceptions\AccountNotConnectedException;

/**
 * Whose money a driver handles: the provider and the merchant's account there. The application builds it
 * (ResolvesPaymentContext). Passed into every call, so drivers keep no state and stay safe in long-running workers.
 */
final readonly class PaymentContext
{
    public function __construct(
        public Provider $provider,
        /** The merchant's account at the provider; null before it is connected. */
        public ?string $providerAccountId,
    ) {}

    public function withAccount(?string $providerAccountId): self
    {
        return new self($this->provider, $providerAccountId);
    }

    public function requireAccount(): string
    {
        return $this->providerAccountId ?? throw new AccountNotConnectedException();
    }
}
