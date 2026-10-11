<?php

return [

    /*
    |--------------------------------------------------------------------------
    | iyzico API Keys
    |--------------------------------------------------------------------------
    |
    | IYZICO_SANDBOX=true uses https://sandbox-api.iyzipay.com; sandbox keys start
    | with "sandbox-" and only work there. Set CASHIER_GATEWAY=iyzico to make
    | iyzico the default cashier-core gateway. Configuration is validated when the
    | gateway is first used; run "php artisan cashier:doctor" to check it.
    |
    */

    'sandbox' => env('IYZICO_SANDBOX', false),

    'api_key' => env('IYZICO_API_KEY'),

    'secret_key' => env('IYZICO_SECRET_KEY'),

    // Leave empty: the sandbox or live host is picked from "sandbox".
    'base_url' => env('IYZICO_BASE_URL'),

    /*
    |--------------------------------------------------------------------------
    | Webhooks
    |--------------------------------------------------------------------------
    |
    | Webhook URL to set in the iyzico merchant panel (payment notifications):
    | https://your-app.com/cashier/webhook/iyzico
    |
    | iyzico only sends the X-IYZ-SIGNATURE-V3 header after the feature has been
    | enabled for your account (entegrasyon@iyzico.com). Never disable
    | verification in production.
    |
    */

    'merchant_id' => env('IYZICO_MERCHANT_ID'),

    'webhook' => [
        'verify' => env('IYZICO_WEBHOOK_VERIFY', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Response Signatures
    |--------------------------------------------------------------------------
    |
    | Verify the "signature" field of payment, 3DS, checkout form and refund
    | responses with the secret key.
    |
    */

    'verify_response_signatures' => env('IYZICO_VERIFY_RESPONSE_SIGNATURES', true),

    /*
    |--------------------------------------------------------------------------
    | Defaults
    |--------------------------------------------------------------------------
    */

    'locale' => env('IYZICO_LOCALE', 'tr'),

    // Used when the billable has no Turkish identity number (TCKN).
    'default_identity_number' => env('IYZICO_DEFAULT_IDENTITY_NUMBER', '11111111111'),

    'http' => [
        'timeout' => env('IYZICO_HTTP_TIMEOUT', 30),
        'connect_timeout' => env('IYZICO_HTTP_CONNECT_TIMEOUT', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Connections (several merchant accounts)
    |--------------------------------------------------------------------------
    |
    | Each connection overrides the settings above. Use it as "iyzico:name":
    |
    |     $user->newSubscription('default', 'pro')->gateway('iyzico:marketplace')->create($method);
    |     Iyzico::gateway('marketplace')->installmentOptions(...);
    |
    | API calls are logged through cashier-core: set CASHIER_LOGGER to a log channel.
    |
    */

    'connections' => [
        // 'marketplace' => [
        //     'api_key' => env('IYZICO_MARKETPLACE_API_KEY'),
        //     'secret_key' => env('IYZICO_MARKETPLACE_SECRET_KEY'),
        //     'merchant_id' => env('IYZICO_MARKETPLACE_MERCHANT_ID'),
        // ],
    ],

];
