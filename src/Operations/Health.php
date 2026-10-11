<?php

namespace CashierIyzico\Operations;

use CashierCore\Gateway\Data\HealthCheck;
use CashierIyzico\Api\IyzicoClient;
use CashierIyzico\IyzicoConfig;
use Illuminate\Support\Str;
use Throwable;

/**
 * cashier:doctor checks: configuration, reachability and the API keys.
 */
final class Health
{
    public function __construct(private IyzicoConfig $config, private IyzicoClient $client)
    {
    }

    /**
     * @return list<HealthCheck>
     */
    public function check(): array
    {
        $checks = [HealthCheck::pass('configuration', ($this->config->sandbox ? 'sandbox' : 'live').", {$this->config->baseUrl}")];

        if ($this->config->sandbox) {
            $checks[] = HealthCheck::warn('environment', 'IYZICO_SANDBOX is on: payments go to the iyzico sandbox.');
        }

        if (! $this->config->verifyWebhooks) {
            $checks[] = HealthCheck::warn('webhooks', 'Webhook signature verification is off (IYZICO_WEBHOOK_VERIFY=false).');
        } elseif ($this->config->merchantId === null) {
            $checks[] = HealthCheck::warn('webhooks', 'IYZICO_MERCHANT_ID is not set: X-IYZ-SIGNATURE-V3 cannot be verified.');
        }

        try {
            // A cheap authenticated call: proves reachability and the API keys.
            $response = $this->client->post('/payment/iyzipos/installment', ['conversationId' => (string) Str::uuid(), 'price' => '100.0']);
        } catch (Throwable $e) {
            return [...$checks, HealthCheck::fail('API', $e->getMessage())];
        }

        $checks[] = $response->successful()
            ? HealthCheck::pass('API', 'reachable, API keys accepted')
            : HealthCheck::fail('API', trim($response->errorCode().' '.$response->errorMessage()));

        return $checks;
    }
}
