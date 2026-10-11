<?php

namespace CashierIyzico;

use CashierCore\Exceptions\GatewayMisconfigured;

/**
 * Validated configuration of one iyzico connection (config/cashier-iyzico.php).
 */
final readonly class IyzicoConfig
{
    public const SANDBOX_URL = 'https://sandbox-api.iyzipay.com';

    public const LIVE_URL = 'https://api.iyzipay.com';

    public function __construct(
        /** "iyzico", or "iyzico:connection". */
        public string $gateway,
        public bool $sandbox,
        public string $apiKey,
        #[\SensitiveParameter] public string $secretKey,
        public string $baseUrl,
        public ?string $merchantId = null,
        public bool $verifyWebhooks = true,
        public bool $verifyResponseSignatures = true,
        public string $locale = 'tr',
        /** Sent when the billable has no Turkish identity number (TCKN). */
        public string $defaultIdentityNumber = '11111111111',
        public int $timeout = 30,
        public int $connectTimeout = 10,
    ) {
    }

    /**
     * @param  array  $config  the "cashier-iyzico" config array
     *
     * @throws GatewayMisconfigured
     */
    public static function fromConfig(array $config, ?string $connection = null): self
    {
        $gateway = 'iyzico'.($connection !== null ? ":{$connection}" : '');

        if ($connection !== null) {
            $overrides = $config['connections'][$connection] ?? throw GatewayMisconfigured::unknownConnection('iyzico', $connection);
            $config = array_replace_recursive($config, $overrides);
        }

        $sandbox = filter_var($config['sandbox'] ?? false, FILTER_VALIDATE_BOOL);
        $apiKey = (string) ($config['api_key'] ?? '');
        $secretKey = (string) ($config['secret_key'] ?? '');
        $baseUrl = rtrim((string) ($config['base_url'] ?? '') ?: ($sandbox ? self::SANDBOX_URL : self::LIVE_URL), '/');

        if ($apiKey === '' || $secretKey === '') {
            throw GatewayMisconfigured::invalid($gateway, 'set IYZICO_API_KEY and IYZICO_SECRET_KEY.');
        }

        // iyzico sandbox keys start with "sandbox-" and only work on the sandbox host.
        $sandboxKeys = str_starts_with($apiKey, 'sandbox-');
        $sandboxUrl = str_contains($baseUrl, 'sandbox');

        if ($sandbox !== $sandboxKeys || $sandbox !== $sandboxUrl) {
            throw GatewayMisconfigured::invalid($gateway, $sandbox
                ? 'IYZICO_SANDBOX is true, but the API key or base URL is not a sandbox one.'
                : 'sandbox keys or the sandbox URL are configured while IYZICO_SANDBOX is false.');
        }

        return new self(
            gateway: $gateway,
            sandbox: $sandbox,
            apiKey: $apiKey,
            secretKey: $secretKey,
            baseUrl: $baseUrl,
            merchantId: isset($config['merchant_id']) && $config['merchant_id'] !== '' ? (string) $config['merchant_id'] : null,
            verifyWebhooks: filter_var($config['webhook']['verify'] ?? true, FILTER_VALIDATE_BOOL),
            verifyResponseSignatures: filter_var($config['verify_response_signatures'] ?? true, FILTER_VALIDATE_BOOL),
            locale: (string) ($config['locale'] ?? 'tr'),
            defaultIdentityNumber: (string) ($config['default_identity_number'] ?? '') ?: '11111111111',
            timeout: (int) ($config['http']['timeout'] ?? 30),
            connectTimeout: (int) ($config['http']['connect_timeout'] ?? 10),
        );
    }
}
