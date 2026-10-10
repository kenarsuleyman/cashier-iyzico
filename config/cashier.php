<?php

return [

    /*
    |--------------------------------------------------------------------------
    | iyzico API Keys
    |--------------------------------------------------------------------------
    |
    | The API key and secret key are used to sign every request (IYZWSv2) and
    | to verify response and webhook signatures. Sandbox keys start with a
    | "sandbox-" prefix and must be used together with the sandbox URL.
    |
    */

    'api_key' => env('IYZICO_API_KEY'),

    'secret_key' => env('IYZICO_SECRET_KEY'),

    'base_url' => env('IYZICO_BASE_URL', 'https://sandbox-api.iyzipay.com'),

    /*
    |--------------------------------------------------------------------------
    | Merchant ID
    |--------------------------------------------------------------------------
    |
    | Your iyzico merchant ID (shown in the merchant panel). It is only needed
    | to verify the X-IYZ-SIGNATURE-V3 header of subscription webhooks.
    |
    */

    'merchant_id' => env('IYZICO_MERCHANT_ID'),

    /*
    |--------------------------------------------------------------------------
    | Cashier Path
    |--------------------------------------------------------------------------
    |
    | The base URI path for Cashier's routes: the webhook endpoint and the
    | callback URLs iyzico posts to after 3DS and checkout form flows.
    |
    */

    'path' => env('CASHIER_PATH', 'iyzico'),

    /*
    |--------------------------------------------------------------------------
    | Webhooks
    |--------------------------------------------------------------------------
    |
    | iyzico only sends the X-IYZ-SIGNATURE-V3 header once the feature has
    | been enabled for your account (entegrasyon@iyzico.com). Keep "verify"
    | enabled in production once it is active.
    |
    */

    'webhook' => [
        'verify' => env('IYZICO_WEBHOOK_VERIFY', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Response Signatures
    |--------------------------------------------------------------------------
    |
    | When enabled, the "signature" field returned by payment, checkout form
    | and refund endpoints is verified with your secret key.
    |
    */

    'verify_response_signatures' => env('IYZICO_VERIFY_RESPONSE_SIGNATURES', true),

    /*
    |--------------------------------------------------------------------------
    | Currency
    |--------------------------------------------------------------------------
    |
    | The default currency for charges. Amounts given to Cashier are always
    | in the currency's minor unit (kuruş / cents), like Laravel Cashier.
    |
    */

    'currency' => env('CASHIER_CURRENCY', 'TRY'),

    'currency_locale' => env('CASHIER_CURRENCY_LOCALE', 'tr'),

    /*
    |--------------------------------------------------------------------------
    | Locale
    |--------------------------------------------------------------------------
    |
    | Language of iyzico responses, error messages and hosted forms (tr|en).
    |
    */

    'locale' => env('IYZICO_LOCALE', 'tr'),

    /*
    |--------------------------------------------------------------------------
    | Subscription Cancellation
    |--------------------------------------------------------------------------
    |
    | iyzico has no "cancel at period end". When a subscription is canceled
    | with cancel(), Cashier keeps it active locally until the end of the
    | period and cancels it at iyzico this many hours before the next
    | charge, from the scheduled "cashier:sync" command.
    |
    */

    'cancel_buffer_hours' => env('CASHIER_CANCEL_BUFFER_HOURS', 24),

    /*
    |--------------------------------------------------------------------------
    | Default Identity Number
    |--------------------------------------------------------------------------
    |
    | iyzico requires a buyer identity number (TCKN). This value is used when
    | the billable model does not provide one, e.g. for non-Turkish buyers.
    |
    */

    'default_identity_number' => env('CASHIER_DEFAULT_IDENTITY_NUMBER', '11111111111'),

    /*
    |--------------------------------------------------------------------------
    | HTTP Options
    |--------------------------------------------------------------------------
    */

    'http' => [
        'timeout' => env('IYZICO_HTTP_TIMEOUT', 30),
        'connect_timeout' => env('IYZICO_HTTP_CONNECT_TIMEOUT', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Logger
    |--------------------------------------------------------------------------
    |
    | The logging channel used to log failed iyzico API requests. Set to
    | null to disable logging.
    |
    */

    'logger' => env('CASHIER_LOGGER'),

];
