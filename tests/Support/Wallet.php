<?php

namespace Sendlyst\Laravel\Tests\Support;

use Illuminate\Database\Eloquent\Model;

/** Credits kept beside the users table, one or more rows per user. */
class Wallet extends Model
{
    protected $table = 'wallets';

    protected $guarded = [];
}
