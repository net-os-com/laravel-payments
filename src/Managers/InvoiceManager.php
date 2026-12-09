<?php

namespace NetOS\Payments\Managers;

use Illuminate\Support\Manager;
use NetOS\Payments\Contracts\ProvidesInvoices;
use NetOS\Payments\Drivers\Stripe\StripeInvoiceDriver;
use Stripe\StripeClient;

/**
 * @method ProvidesInvoices driver(?string $driver = null)
 */
class InvoiceManager extends Manager
{
    public function getDefaultDriver(): string
    {
        return $this->config->get('payments.drivers.invoices', 'stripe');
    }

    public function createStripeDriver(): ProvidesInvoices
    {
        return new StripeInvoiceDriver($this->container->make(StripeClient::class));
    }
}
