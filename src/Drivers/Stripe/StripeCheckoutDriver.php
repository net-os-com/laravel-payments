<?php

namespace NetOS\Payments\Drivers\Stripe;

use NetOS\Payments\Contracts\ProcessesCheckouts;
use NetOS\Payments\Data\CheckoutLineItemData;
use NetOS\Payments\Data\CreateCheckoutData;
use NetOS\Payments\Data\CustomerDetailsData;
use NetOS\Payments\Data\ProviderCheckoutData;
use NetOS\Payments\Enums\CheckoutStatus;
use NetOS\Payments\Enums\TaxBehavior;
use NetOS\Payments\PaymentContext;
use InvalidArgumentException;
use Stripe\Checkout\Session;
use Stripe\StripeClient;

/**
 * Stripe Checkout as a direct charge on the connected account. Stripe calculates the tax (Stripe Tax), applies the
 * promotion code and creates and emails the invoice.
 */
class StripeCheckoutDriver implements ProcessesCheckouts
{
    private const int MIN_EXPIRY_MINUTES = 30;

    private const int MAX_EXPIRY_MINUTES = 24 * 60;

    public function __construct(
        private readonly StripeClient $stripe,
    ) {}

    public function create(PaymentContext $context, CreateCheckoutData $data): ProviderCheckoutData
    {
        $this->assertValidExpiry($data);

        $params = [
            'mode' => 'payment',
            'line_items' => array_map(fn (CheckoutLineItemData $item): array => [
                'quantity' => $item->quantity,
                'price_data' => [
                    'currency' => $data->currency,
                    'unit_amount' => $item->unitAmount,
                    'tax_behavior' => $data->taxBehavior->value,
                    'product_data' => ['name' => $item->description],
                ],
            ], $data->lineItems),
            // Sends the receipt even when the account holder turned off receipt emails in their dashboard.
            'payment_intent_data' => [
                'description' => $data->description,
                'metadata' => $data->metadata,
                'receipt_email' => $data->customerEmail,
            ],
            'success_url' => $data->successUrl,
            'cancel_url' => $data->cancelUrl,
            'expires_at' => $data->expiresAt->getTimestamp(),
            'metadata' => $data->metadata,
            'billing_address_collection' => 'required',
            'tax_id_collection' => ['enabled' => true],
            'automatic_tax' => ['enabled' => true],
            'invoice_creation' => [
                'enabled' => true,
                'invoice_data' => array_filter([
                    'description' => $data->description,
                    'footer' => $data->invoiceFooter,
                    'metadata' => $data->metadata,
                    'rendering_options' => [
                        'amount_tax_display' => $data->taxBehavior === TaxBehavior::EXCLUSIVE ? 'exclude_tax' : 'include_inclusive_tax',
                    ],
                ]),
            ],
        ];

        // Stripe Tax and the tax id field need the billing details the returning customer enters saved on the customer.
        $params += $data->providerCustomerId === null
            ? ['customer_email' => $data->customerEmail, 'customer_creation' => 'always']
            : ['customer' => $data->providerCustomerId, 'customer_update' => ['name' => 'auto', 'address' => 'auto']];

        // A code the customer typed in the application, which checked its start date, is applied here. Stripe's own
        // code field is never offered: Stripe promotion codes have no start date, so it would accept scheduled codes.
        if ($data->providerPromotionCodeId !== null) {
            $params['discounts'] = [['promotion_code' => $data->providerPromotionCodeId]];
        }

        // Google Pay and Apple Pay come with card. Stripe leaves out a method the account can not use.
        if ($data->paymentMethods !== null) {
            $params['allowed_payment_method_types'] = $data->paymentMethods;
        }

        // Stripe Checkout does not use the primary color of the account's branding.
        if ($data->buttonColor !== null) {
            $params['branding_settings'] = ['button_color' => $data->buttonColor];
        }

        return $this->toData(
            $this->stripe->checkout->sessions->create($params, ['stripe_account' => $context->requireAccount()]),
        );
    }

    /**
     * Stripe only accepts an expiry 30 minutes to 24 hours ahead.
     */
    private function assertValidExpiry(CreateCheckoutData $data): void
    {
        $minutesAhead = now()->diffInMinutes($data->expiresAt, false);

        if ($minutesAhead < self::MIN_EXPIRY_MINUTES || $minutesAhead > self::MAX_EXPIRY_MINUTES) {
            throw new InvalidArgumentException('A Stripe checkout must expire between 30 minutes and 24 hours from now.');
        }
    }

    public function fetch(PaymentContext $context, string $providerCheckoutId): ProviderCheckoutData
    {
        return $this->toData(
            $this->stripe->checkout->sessions->retrieve($providerCheckoutId, [], ['stripe_account' => $context->requireAccount()]),
        );
    }

    public function expire(PaymentContext $context, string $providerCheckoutId): ProviderCheckoutData
    {
        return $this->toData(
            $this->stripe->checkout->sessions->expire($providerCheckoutId, [], ['stripe_account' => $context->requireAccount()]),
        );
    }

    private function toData(Session $session): ProviderCheckoutData
    {
        $status = match (true) {
            $session->payment_status === 'paid' || $session->payment_status === 'no_payment_required' => CheckoutStatus::PAID,
            $session->status === 'expired' => CheckoutStatus::EXPIRED,
            default => CheckoutStatus::OPEN,
        };

        return new ProviderCheckoutData(
            providerCheckoutId: $session->id,
            url: $session->url,
            status: $status,
            amountTotal: $session->amount_total,
            amountDiscount: $session->total_details?->amount_discount,
            amountTax: $session->total_details?->amount_tax,
            providerPaymentId: is_string($session->payment_intent) ? $session->payment_intent : $session->payment_intent?->id,
            providerInvoiceId: is_string($session->invoice) ? $session->invoice : $session->invoice?->id,
            customerName: $session->customer_details?->name,
            metadata: $session->metadata?->toArray() ?? [],
            customer: $this->customerDetails($session),
            providerCustomerId: is_string($session->customer) ? $session->customer : $session->customer?->id,
        );
    }

    private function customerDetails(Session $session): ?CustomerDetailsData
    {
        $details = $session->customer_details;

        if ($details === null) {
            return null;
        }

        $address = $details->address;
        $taxId = $details->tax_ids[0] ?? null;

        return new CustomerDetailsData(
            name: $details->name,
            email: $details->email,
            companyName: $details->business_name ?? null,
            addressLine1: $address?->line1,
            addressLine2: $address?->line2,
            postalCode: $address?->postal_code,
            city: $address?->city,
            country: $address?->country,
            taxIdType: $taxId?->type,
            taxIdValue: $taxId?->value,
        );
    }
}
