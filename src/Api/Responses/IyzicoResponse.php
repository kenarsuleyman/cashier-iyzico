<?php

namespace CashierIyzico\Api\Responses;

use CashierIyzico\Api\Signature;

/**
 * A decoded iyzico response: {"status": "success"|"failure", "errorCode", "errorMessage", ...}.
 */
class IyzicoResponse
{
    /** /payment/detail: "no payment record found for the merchant". */
    public const PAYMENT_NOT_FOUND = '5087';

    /** Rate limit exceeded. */
    public const RATE_LIMITED = '50000';

    final public function __construct(
        protected array $data,
        public readonly int $httpStatus = 200,
    ) {
    }

    public function successful(): bool
    {
        return ($this->data['status'] ?? null) === 'success';
    }

    public function failed(): bool
    {
        return ! $this->successful();
    }

    public function errorCode(): ?string
    {
        return isset($this->data['errorCode']) ? (string) $this->data['errorCode'] : null;
    }

    public function errorMessage(): ?string
    {
        return $this->data['errorMessage'] ?? null;
    }

    public function errorGroup(): ?string
    {
        return $this->data['errorGroup'] ?? null;
    }

    /**
     * Card and bank declines are 5-digit codes; shorter ones are rejected requests.
     */
    public function isDecline(): bool
    {
        return $this->errorCode() !== null && strlen($this->errorCode()) >= 5;
    }

    /** The outcome cannot be known: a 5xx, or a failure without an error code. */
    public function outcomeUnknown(): bool
    {
        return $this->httpStatus >= 500 || ($this->failed() && $this->errorCode() === null);
    }

    public function rateLimited(): bool
    {
        return $this->errorCode() === self::RATE_LIMITED;
    }

    public function paymentId(): ?string
    {
        return isset($this->data['paymentId']) ? (string) $this->data['paymentId'] : null;
    }

    /** "SUCCESS" / "FAILURE" on payment detail and checkout form results. */
    public function paymentStatus(): ?string
    {
        return $this->data['paymentStatus'] ?? null;
    }

    /**
     * The response "signature" matches; responses without one pass (not every endpoint signs).
     *
     * @param  list<string>  $fields  one of the Signature::* field lists
     */
    public function signatureValid(Signature $signature, array $fields): bool
    {
        return ! isset($this->data['signature']) || $signature->verifyResponse($this->data, $fields);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return data_get($this->data, $key, $default);
    }

    public function toArray(): array
    {
        return $this->data;
    }
}
