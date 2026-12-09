<?php

namespace NetOS\Payments;

use NetOS\Payments\Contracts\ManagesAccounts;
use NetOS\Payments\Contracts\ManagesDiscountCodes;
use NetOS\Payments\Contracts\ProcessesCheckouts;
use NetOS\Payments\Contracts\ProvidesInvoices;
use NetOS\Payments\Contracts\TranslatesWebhooks;
use NetOS\Payments\Enums\Provider;
use NetOS\Payments\Managers\AccountManager;
use NetOS\Payments\Managers\CheckoutManager;
use NetOS\Payments\Managers\DiscountCodeManager;
use NetOS\Payments\Managers\InvoiceManager;
use NetOS\Payments\Managers\WebhookManager;

/**
 * The entry point of the package: one manager per capability. Accounts, checkouts and webhooks follow the context's
 * provider; invoices and discount codes follow the driver set in config('payments.drivers').
 */
class Payments
{
    public function __construct(
        private readonly AccountManager $accounts,
        private readonly CheckoutManager $checkouts,
        private readonly InvoiceManager $invoices,
        private readonly DiscountCodeManager $discountCodes,
        private readonly WebhookManager $webhooks,
    ) {}

    public function accounts(PaymentContext $context): ManagesAccounts
    {
        return $this->accounts->driver($context->provider->value);
    }

    public function checkouts(PaymentContext $context): ProcessesCheckouts
    {
        return $this->checkouts->driver($context->provider->value);
    }

    public function invoices(): ProvidesInvoices
    {
        return $this->invoices->driver();
    }

    public function discounts(): ManagesDiscountCodes
    {
        return $this->discountCodes->driver();
    }

    public function webhooks(Provider $provider = Provider::STRIPE): TranslatesWebhooks
    {
        return $this->webhooks->driver($provider->value);
    }
}
