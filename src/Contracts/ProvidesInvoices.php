<?php

namespace NetOS\Payments\Contracts;

use NetOS\Payments\Data\InvoiceData;
use NetOS\Payments\PaymentContext;

/**
 * The invoice of a paid checkout. The provider creates, numbers and emails it; the application only reads it.
 */
interface ProvidesInvoices
{
    public function find(PaymentContext $context, string $providerInvoiceId): InvoiceData;
}
