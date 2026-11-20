<?php

namespace Sendlyst\Laravel\Tests\Support;

use Illuminate\Database\Eloquent\Model;

class Package extends Model
{
    public $timestamps = false;

    protected $guarded = [];
}
