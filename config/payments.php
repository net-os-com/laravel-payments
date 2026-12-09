<?php

return [
    /*
    | The database connections of the package's models. Central models (accounts, webhook events) live next to the
    | owner of an account; tenant models (discount codes) live wherever the application keeps its bookings.
    */
    'connections' => [
        'central' => env('PAYMENTS_CENTRAL_CONNECTION'),
        'tenant' => env('PAYMENTS_TENANT_CONNECTION'),
    ],

    /*
    | Which driver reads invoices and manages discount codes. Accounts, checkouts and webhooks follow the provider of
    | the payment context. Register another driver with extend() on the capability's manager and name it here.
    */
    'drivers' => [
        'invoices' => env('PAYMENTS_INVOICE_DRIVER', 'stripe'),
        'discount_codes' => env('PAYMENTS_DISCOUNT_CODE_DRIVER', 'stripe'),
    ],

    // | The queue of the webhook job.
    'queue' => env('PAYMENTS_QUEUE', 'payments'),

    // | The webhook route is registered as {prefix}/{provider}.
    'webhook_path' => 'payments/webhooks',

    'stripe' => [
        'secret' => env('STRIPE_SECRET'),
        // Each event destination signs with its own secret: one for snapshot events of connected accounts, one for
        // thin (v2) events.
        'webhook_secrets' => [
            'snapshot' => env('STRIPE_WEBHOOK_SECRET'),
            'thin' => env('STRIPE_THIN_WEBHOOK_SECRET'),
        ],
        'country' => env('STRIPE_ACCOUNT_COUNTRY', 'nl'),
        'currency' => env('STRIPE_ACCOUNT_CURRENCY', 'eur'),
    ],
];
