<?php

namespace NetOS\Payments\Drivers\Stripe;

use NetOS\Payments\Contracts\ProvidesInvoices;
use NetOS\Payments\Data\InvoiceData;
use NetOS\Payments\PaymentContext;
use Stripe\StripeClient;

/**
 * Stripe creates, numbers, renders and emails the invoice inside Checkout; the application reads it.
 */
class StripeInvoiceDriver implements ProvidesInvoices
{
    public function __construct(
        private readonly StripeClient $stripe,
    ) {}

    public function find(PaymentContext $context, string $providerInvoiceId): InvoiceData
    {
        $invoice = $this->stripe->invoices->retrieve($providerInvoiceId, [], ['stripe_account' => $context->requireAccount()]);
        $credited = (int) $invoice->post_payment_credit_notes_amount;

        return new InvoiceData(
            providerInvoiceId: $invoice->id,
            number: $invoice->number,
            // Stripe keeps a credited invoice "paid"; a refund made on the invoice adds a credit note.
            status: match (true) {
                $credited > 0 && $credited >= $invoice->total => 'credited',
                $credited > 0 => 'partially_credited',
                default => (string) $invoice->status,
            },
            hostedUrl: $invoice->hosted_invoice_url,
            pdfUrl: $invoice->invoice_pdf,
        );
    }
}
