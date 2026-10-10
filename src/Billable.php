<?php

namespace CashierIyzico;

use CashierIyzico\Concerns\ManagesCustomer;
use CashierIyzico\Concerns\ManagesPaymentMethods;
use CashierIyzico\Concerns\ManagesSubscriptions;
use CashierIyzico\Concerns\PerformsCharges;

trait Billable
{
    use ManagesCustomer;
    use ManagesPaymentMethods;
    use ManagesSubscriptions;
    use PerformsCharges;

    /**
     * Initialize the trait on the model instance.
     */
    public function initializeBillable(): void
    {
        $this->mergeCasts(['trial_ends_at' => 'datetime']);
    }
}
