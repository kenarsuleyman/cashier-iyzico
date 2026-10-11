<?php

namespace CashierIyzico\Api;

use CashierCore\Events\GatewayCalled;
use CashierIyzico\Api\Responses\IyzicoResponse;
use CashierIyzico\Exceptions\IyzicoApiException;
use CashierIyzico\IyzicoConfig;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;

/**
 * Minimal iyzico REST client using IYZWSv2 (HMACSHA256) authentication.
 *
 * Business failures ("status": "failure") come back as an IyzicoResponse; only transport
 * failures (connection errors, non-JSON bodies) throw IyzicoApiException.
 *
 * @see .reference/iyzico-docs/tr/on-hazirliklar/kimlik-dogrulama/hmacsha256-kimlik-dogrulama.md
 */
class IyzicoClient
{
    /** Request fields that must never be logged. */
    protected const SENSITIVE = ['paymentCard.cardNumber', 'paymentCard.cvc', 'card.cardNumber'];

    public function __construct(protected HttpFactory $http, protected IyzicoConfig $config)
    {
    }

    public function get(string $path, array $query = []): IyzicoResponse
    {
        return $this->request('GET', $path, null, $query);
    }

    public function post(string $path, array $body = []): IyzicoResponse
    {
        return $this->request('POST', $path, $body);
    }

    public function delete(string $path, ?array $body = null): IyzicoResponse
    {
        return $this->request('DELETE', $path, $body);
    }

    /**
     * Send a signed request.
     *
     * @throws IyzicoApiException on connection errors and non-JSON responses
     */
    public function request(string $method, string $path, ?array $body = null, array $query = []): IyzicoResponse
    {
        $path = '/'.ltrim($path, '/');

        if (is_array($body) && ! array_key_exists('locale', $body)) {
            $body['locale'] = $this->config->locale;
        }

        $json = $body === null || $body === [] ? '' : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $randomKey = $this->randomKey();
        $url = $this->config->baseUrl.$path.($query ? '?'.http_build_query($query) : '');
        $started = microtime(true);

        $pending = $this->http
            ->withHeaders([
                'Accept' => 'application/json',
                'Authorization' => $this->authorization($path, $json, $randomKey),
                'x-iyzi-rnd' => $randomKey,
                'x-iyzi-client-version' => 'cashier-iyzico',
            ])
            ->timeout($this->config->timeout)
            ->connectTimeout($this->config->connectTimeout);

        $pending = $json !== '' ? $pending->withBody($json, 'application/json') : $pending->contentType('application/json');

        try {
            $response = $pending->send($method, $url);
        } catch (ConnectionException $e) {
            $this->report($method, $path, $body ?? $query, null, null, $started, $e->getMessage());

            throw IyzicoApiException::connectionFailed($method, $path, $e);
        }

        $data = $response->json();
        $this->report($method, $path, $body ?? $query, is_array($data) ? $data : mb_substr($response->body(), 0, 1000), $response->status(), $started);

        if (! is_array($data)) {
            throw IyzicoApiException::invalidResponse($method, $path, $response->status(), $response->body());
        }

        return new IyzicoResponse($data, $response->status());
    }

    /**
     * Build the IYZWSv2 Authorization header value.
     *
     * signature = hex(HMACSHA256(randomKey + uriPath + body, secretKey))
     * header    = "IYZWSv2 " + base64("apiKey:{key}&randomKey:{rnd}&signature:{signature}")
     */
    public function authorization(string $path, string $body, string $randomKey): string
    {
        $signature = hash_hmac('sha256', $randomKey.strtok($path, '?').$body, $this->config->secretKey);

        return 'IYZWSv2 '.base64_encode('apiKey:'.$this->config->apiKey.'&randomKey:'.$randomKey.'&signature:'.$signature);
    }

    protected function randomKey(): string
    {
        return (string) (int) (microtime(true) * 1000).random_int(100000000, 999999999);
    }

    protected function report(string $method, string $path, array $request, array|string|null $response, ?int $status, float $started, ?string $error = null): void
    {
        foreach (self::SENSITIVE as $field) {
            if (data_get($request, $field) !== null) {
                data_set($request, $field, '***');
            }
        }

        GatewayCalled::dispatch($this->config->gateway, $method, $path, $request, $response, $status, (microtime(true) - $started) * 1000, $error);
    }
}
