<?php

namespace CashierIyzico\Tests\Unit;

use CashierIyzico\Cashier;
use CashierIyzico\Subscription;
use CashierIyzico\Tests\TestCase;
use Illuminate\Support\Carbon;

class CashierTest extends TestCase
{
    public function test_minor_units_convert_to_iyzico_decimals(): void
    {
        $this->assertSame('10', Cashier::toDecimal(1000));
        $this->assertSame('10.5', Cashier::toDecimal(1050));
        $this->assertSame('10.05', Cashier::toDecimal(1005));
        $this->assertSame('0.99', Cashier::toDecimal(99));
        $this->assertSame('1', Cashier::toDecimal(100));
    }

    public function test_iyzico_decimals_convert_to_minor_units(): void
    {
        $this->assertSame(1050, Cashier::toMinorUnits('10.5'));
        $this->assertSame(1050, Cashier::toMinorUnits(10.5));
        $this->assertSame(1000, Cashier::toMinorUnits('10'));
        $this->assertSame(1005, Cashier::toMinorUnits('10.05'));
        $this->assertSame(10136, Cashier::toMinorUnits(101.36));
        $this->assertSame(32, Cashier::toMinorUnits('0.32450000'));
        $this->assertSame(0, Cashier::toMinorUnits(null));
    }

    public function test_iyzico_timestamps_in_milliseconds_and_seconds(): void
    {
        $this->assertSame(1758704403, Cashier::toCarbon(1758704403161)->getTimestamp());
        $this->assertSame(1758704403, Cashier::toCarbon(1758704403)->getTimestamp());
        $this->assertNull(Cashier::toCarbon(null));
        $this->assertNull(Cashier::toCarbon(0));
    }

    public function test_amounts_are_formatted(): void
    {
        $this->assertSame('$10.50', Cashier::formatAmount(1050, 'USD', 'en'));
    }

    public function test_current_period_end_is_derived_from_orders(): void
    {
        Carbon::setTestNow('2026-10-10 12:00:00');

        $orders = [
            ['startPeriod' => Carbon::parse('2026-09-15')->getTimestampMs(), 'endPeriod' => Carbon::parse('2026-10-15')->getTimestampMs(), 'orderStatus' => 'SUCCESS'],
            ['startPeriod' => Carbon::parse('2026-10-15')->getTimestampMs(), 'endPeriod' => Carbon::parse('2026-11-15')->getTimestampMs(), 'orderStatus' => 'WAITING'],
        ];

        $this->assertSame('2026-10-15', Subscription::currentPeriodEnd($orders)->toDateString());

        // On trial, no period covers "now": the next charge starts the next period.
        $trialOrders = [
            ['startPeriod' => Carbon::parse('2026-10-20')->getTimestampMs(), 'endPeriod' => Carbon::parse('2026-11-20')->getTimestampMs(), 'orderStatus' => 'WAITING'],
        ];

        $this->assertSame('2026-10-20', Subscription::currentPeriodEnd($trialOrders)->toDateString());
        $this->assertNull(Subscription::currentPeriodEnd([]));

        Carbon::setTestNow();
    }
}
