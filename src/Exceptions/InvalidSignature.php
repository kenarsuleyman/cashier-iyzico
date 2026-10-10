<?php

namespace CashierIyzico\Exceptions;

use Exception;

class InvalidSignature extends Exception
{
    public static function forResponse(string $endpoint): static
    {
        return new static("The signature of the iyzico response from [{$endpoint}] could not be verified.");
    }

    public static function forCallback(): static
    {
        return new static('The signature of the iyzico callback could not be verified.');
    }
}
