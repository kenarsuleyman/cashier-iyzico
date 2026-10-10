<?php

return [

    /*
    |--------------------------------------------------------------------------
    | iyzico API Keys
    |--------------------------------------------------------------------------
    |
    | Sandbox keys start with "sandbox-" and must be used with the sandbox URL.
    | Set CASHIER_GATEWAY=iyzico to make iyzico the default cashier-core gateway.
    |
    */

    'api_key' => env('IYZICO_API_KEY'),

    'secret_key' => env('IYZICO_SECRET_KEY'),

    'base_url' => env('IYZICO_BASE_URL', 'https://sandbox-api.iyzipay.com'),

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

    'logger' => env('IYZICO_LOGGER'),

];
