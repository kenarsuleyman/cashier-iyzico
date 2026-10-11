<?php

namespace CashierIyzico;

use CashierCore\Cashier;
use CashierCore\Exceptions\GatewayMisconfigured;

/**
 * Typed access to the iyzico driver and its extras:
 *
 *     Iyzico::gateway()->installmentOptions(Money::of(10000, 'TRY'), '552879');
 *     Iyzico::gateway('marketplace')->binCheck('552879');
 */
final class Iyzico
{
    /**
     * @param  string|null  $connection  a connection from config('cashier-iyzico.connections')
     */
    public static function gateway(?string $connection = null): IyzicoGateway
    {
        $gateway = Cashier::gateway('iyzico'.($connection !== null ? ":{$connection}" : ''));

        return $gateway instanceof IyzicoGateway
            ? $gateway
            : throw GatewayMisconfigured::invalid('iyzico', 'the registered "iyzico" driver is not '.IyzicoGateway::class.'.');
    }
}
