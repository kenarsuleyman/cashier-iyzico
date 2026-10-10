<?php

namespace CashierIyzico\Tests\Fixtures;

use CashierIyzico\Billable;
use Illuminate\Database\Eloquent\Model;

class User extends Model
{
    use Billable;

    protected $guarded = [];

    public function iyzicoBillingAddress(): ?array
    {
        return [
            'contactName' => $this->name,
            'address' => 'Altunizade Mah. İnci Çıkmazı Sokak No: 3',
            'city' => 'Istanbul',
            'country' => 'Turkey',
            'zipCode' => '34742',
        ];
    }
}
