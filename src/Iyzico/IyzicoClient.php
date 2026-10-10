<?php

namespace CashierIyzico\Iyzico;

use CashierIyzico\Exceptions\IyzicoApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

/**
 * Minimal iyzico REST client using IYZWSv2 (HMACSHA256) authentication.
 *
 * @see .reference/iyzico-docs/tr/on-hazirliklar/kimlik-dogrulama/hmacsha256-kimlik-dogrulama.md
 */
class IyzicoClient
{
    public function __construct(
        protected HttpFactory $http,
        protected string $apiKey,
        protected string $secretKey,
        protected string $baseUrl,
        protected array $options = [],
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    public function get(string $path, array $query = []): array
    {
        return $this->request('GET', $path, null, $query);
    }

    public function post(string $path, array $body = []): array
    {
        return $this->request('POST', $path, $body);
    }

    public function delete(string $path, ?array $body = null): array
    {
        return $this->request('DELETE', $path, $body);
    }

    /**
     * Send a signed request and return the decoded body.
     *
     * @throws \CashierIyzico\Exceptions\IyzicoApiException
     */
    public function request(string $method, string $path, ?array $body = null, array $query = []): array
    {
        $path = '/'.ltrim($path, '/');

        if (is_array($body) && ! array_key_exists('locale', $body) && isset($this->options['locale'])) {
            $body['locale'] = $this->options['locale'];
        }

        $json = $body === null || $body === [] ? '' : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $randomKey = $this->randomKey();

        $url = $this->baseUrl.$path.($query ? '?'.http_build_query($query) : '');

        $pending = $this->http
            ->withHeaders([
                'Accept' => 'application/json',
                'Authorization' => $this->authorization($path, $json, $randomKey),
                'x-iyzi-rnd' => $randomKey,
                'x-iyzi-client-version' => 'cashier-iyzico',
            ])
            ->timeout((int) ($this->options['timeout'] ?? 30))
            ->connectTimeout((int) ($this->options['connect_timeout'] ?? 10));

        if ($json !== '') {
            $pending = $pending->withBody($json, 'application/json');
        } else {
            $pending = $pending->contentType('application/json');
        }

        try {
            $response = $pending->send($method, $url);
        } catch (ConnectionException $e) {
            throw IyzicoApiException::connectionFailed($method, $path, $e);
        }

        return $this->handleResponse($method, $path, $response);
    }

    /**
     * Build the IYZWSv2 Authorization header value.
     *
     * signature = hex(HMACSHA256(randomKey + uriPath + body, secretKey))
     * header    = "IYZWSv2 " + base64("apiKey:{key}&randomKey:{rnd}&signature:{signature}")
     */
    public function authorization(string $path, string $body, string $randomKey): string
    {
        $uriPath = strtok($path, '?');

        $signature = hash_hmac('sha256', $randomKey.$uriPath.$body, $this->secretKey);

        return 'IYZWSv2 '.base64_encode(
            'apiKey:'.$this->apiKey.'&randomKey:'.$randomKey.'&signature:'.$signature
        );
    }

    protected function handleResponse(string $method, string $path, Response $response): array
    {
        $data = $response->json();

        if (! is_array($data)) {
            $this->log($method, $path, ['http_status' => $response->status(), 'body' => $response->body()]);

            throw IyzicoApiException::invalidResponse($method, $path, $response->status(), $response->body());
        }

        if (($data['status'] ?? null) !== 'success') {
            $this->log($method, $path, $data);

            throw IyzicoApiException::fromResponse($data, $response->status());
        }

        return $data;
    }

    protected function randomKey(): string
    {
        return (string) (int) (microtime(true) * 1000).random_int(100000000, 999999999);
    }

    protected function log(string $method, string $path, array $context): void
    {
        if (! empty($this->options['logger'])) {
            Log::channel($this->options['logger'])->error("iyzico request failed: {$method} {$path}", $context);
        }
    }
}
