<?php

namespace CashierIyzico\Exceptions;

use Exception;
use Throwable;

class IyzicoApiException extends Exception
{
    /**
     * The iyzico error code (e.g. "10051" insufficient funds).
     */
    public ?string $errorCode = null;

    /**
     * The iyzico error group (e.g. "NOT_SUFFICIENT_FUNDS").
     */
    public ?string $errorGroup = null;

    /**
     * The full decoded response body, when available.
     */
    public array $response = [];

    public int $httpStatus = 0;

    public static function fromResponse(array $response, int $httpStatus = 200): static
    {
        $exception = new static(
            $response['errorMessage'] ?? 'iyzico request failed.',
        );

        $exception->errorCode = isset($response['errorCode']) ? (string) $response['errorCode'] : null;
        $exception->errorGroup = $response['errorGroup'] ?? null;
        $exception->response = $response;
        $exception->httpStatus = $httpStatus;

        return $exception;
    }

    public static function invalidResponse(string $method, string $path, int $status, string $body): static
    {
        $exception = new static("iyzico returned an invalid response for {$method} {$path} (HTTP {$status}).");

        $exception->httpStatus = $status;
        $exception->response = ['body' => $body];

        return $exception;
    }

    public static function connectionFailed(string $method, string $path, Throwable $previous): static
    {
        return new static("Could not connect to iyzico for {$method} {$path}: {$previous->getMessage()}", 0, $previous);
    }

    /**
     * Determine if iyzico rejected the request because the rate limit was exceeded.
     */
    public function isRateLimited(): bool
    {
        return $this->errorCode === '50000';
    }
}
