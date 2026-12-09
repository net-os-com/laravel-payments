<?php

namespace NetOS\Payments\Managers;

use Illuminate\Support\Manager;
use NetOS\Payments\Contracts\ManagesDiscountCodes;
use NetOS\Payments\Drivers\Stripe\StripeDiscountCodeDriver;
use Stripe\StripeClient;

/**
 * @method ManagesDiscountCodes driver(?string $driver = null)
 */
class DiscountCodeManager extends Manager
{
    public function getDefaultDriver(): string
    {
        return $this->config->get('payments.drivers.discount_codes', 'stripe');
    }

    public function createStripeDriver(): ManagesDiscountCodes
    {
        return new StripeDiscountCodeDriver($this->container->make(StripeClient::class));
    }
}
