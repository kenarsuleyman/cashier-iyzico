<?php

namespace CashierIyzico\Exceptions;

use Exception;

class InvalidCustomer extends Exception
{
    public static function notYetCreated($owner): static
    {
        return new static(class_basename($owner).' is not an iyzico subscription customer yet. Start a subscription first.');
    }

    public static function noCardStorage($owner): static
    {
        return new static(class_basename($owner).' has no stored cards on iyzico yet. Add a payment method first.');
    }

    public static function missingDetails($owner, string $field): static
    {
        return new static(class_basename($owner)." is missing the [{$field}] required by iyzico.");
    }
}
