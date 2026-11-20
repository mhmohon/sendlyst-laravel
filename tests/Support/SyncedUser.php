<?php

namespace Sendlyst\Laravel\Tests\Support;

use Illuminate\Database\Eloquent\Model;
use Sendlyst\Laravel\Concerns\SyncsToSendlyst;

class SyncedUser extends Model
{
    use SyncsToSendlyst;

    protected $table = 'users';

    protected $guarded = [];

    public static bool $syncGate = true;

    public function sendlystShouldSync(): bool
    {
        return static::$syncGate;
    }
}
