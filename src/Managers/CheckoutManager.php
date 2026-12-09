<?php

namespace NetOS\Payments\Managers;

use Illuminate\Support\Manager;
use NetOS\Payments\Contracts\ProcessesCheckouts;
use NetOS\Payments\Drivers\Stripe\StripeCheckoutDriver;
use Stripe\StripeClient;

/**
 * @method ProcessesCheckouts driver(?string $driver = null)
 */
class CheckoutManager extends Manager
{
    public function getDefaultDriver(): string
    {
        return 'stripe';
    }

    public function createStripeDriver(): ProcessesCheckouts
    {
        return new StripeCheckoutDriver($this->container->make(StripeClient::class));
    }
}
