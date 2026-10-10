<?php

namespace CashierIyzico\Exceptions;

use CashierIyzico\Payment;

/**
 * Thrown when a charge is declined or a 3DS verification fails.
 */
class IncompletePayment extends IyzicoApiException
{
    /**
     * The payment, when iyzico returned one.
     */
    public ?Payment $payment = null;

    public static function failed(Payment $payment): static
    {
        $exception = new static($payment->errorMessage ?? 'The payment was not successful.');

        $exception->payment = $payment;
        $exception->response = $payment->asIyzicoPayment();
        $exception->errorCode = isset($exception->response['errorCode']) ? (string) $exception->response['errorCode'] : null;

        return $exception;
    }

    public static function fromApiException(IyzicoApiException $e): static
    {
        $exception = new static($e->getMessage(), $e->getCode(), $e);

        $exception->errorCode = $e->errorCode;
        $exception->errorGroup = $e->errorGroup;
        $exception->response = $e->response;
        $exception->httpStatus = $e->httpStatus;

        return $exception;
    }

    public static function threedsFailed(array $callback): static
    {
        $exception = new static('The 3D Secure verification was not successful (mdStatus: '.($callback['mdStatus'] ?? 'unknown').').');

        $exception->response = $callback;

        return $exception;
    }
}
