<?php

namespace NetOS\Payments\Data;

use Spatie\LaravelData\Data;

/**
 * What the provider has set on the account now.
 */
class AccountConfigurationData extends Data
{
    /**
     * @param list<string> $locales
     * @param list<string> $taxRegistrationCountries ISO 3166-1 alpha-2 codes of the active tax registrations.
     * @param bool $hasDefaultTaxId Whether the account puts its own tax id on every invoice by default.
     */
    public function __construct(
        public ?string $displayName,
        public ?string $primaryColor,
        public ?string $secondaryColor,
        public bool $hasLogo,
        public bool $hasIcon,
        public ?string $statementDescriptor,
        public ?string $supportEmail,
        public ?string $supportPhone,
        public ?string $supportUrl,
        public array $locales,
        public ?string $currency,
        public ?string $taxStatus = null,
        public array $taxRegistrationCountries = [],
        public bool $hasHeadOfficeAddress = false,
        public bool $hasSupportAddress = false,
        public bool $hasDefaultTaxId = false,
    ) {}
}
