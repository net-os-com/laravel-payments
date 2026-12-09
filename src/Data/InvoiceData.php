<?php

namespace NetOS\Payments\Data;

use Spatie\LaravelData\Data;

class InvoiceData extends Data
{
    public function __construct(
        public string $providerInvoiceId,
        /** Null until the invoice is finalized. */
        public ?string $number,
        public string $status,
        /** A page where the customer views the invoice. The provider's links expire, so fetch them when needed. */
        public ?string $hostedUrl,
        public ?string $pdfUrl,
    ) {}
}
