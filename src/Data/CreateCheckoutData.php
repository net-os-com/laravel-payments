<?php

namespace NetOS\Payments\Data;

use Carbon\CarbonImmutable;
use NetOS\Payments\Enums\TaxBehavior;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

class CreateCheckoutData extends Data
{
    /**
     * @param array<CheckoutLineItemData> $lineItems
     * @param array<string, string> $metadata
     * @param null|list<string> $paymentMethods
     */
    public function __construct(
        #[DataCollectionOf(CheckoutLineItemData::class)]
        public array $lineItems,
        public string $currency,
        public string $customerEmail,
        public string $successUrl,
        public string $cancelUrl,
        public CarbonImmutable $expiresAt,
        /** The provider's promotion code to apply; the application validated it first. */
        public ?string $providerPromotionCodeId,
        public string $description,
        /** Printed at the bottom of the provider's invoice. */
        public ?string $invoiceFooter = null,
        public array $metadata = [],
        /** A returning customer at the provider; null creates a new one from the email. */
        public ?string $providerCustomerId = null,
        /** Hex, e.g. #0A2D51, for this checkout; null leaves it to the branding of the account. */
        public ?string $buttonColor = null,
        public TaxBehavior $taxBehavior = TaxBehavior::INCLUSIVE,
        /** The provider's names, e.g. card and ideal; null offers every method that is on for the account. */
        public ?array $paymentMethods = null,
    ) {}
}
