<?php

namespace CashierIyzico\Tests\Fixtures;

use CashierCore\Billable;
use Illuminate\Database\Eloquent\Model;

class User extends Model
{
    use Billable;

    protected $guarded = [];
}
