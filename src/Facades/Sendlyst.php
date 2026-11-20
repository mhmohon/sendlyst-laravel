<?php

namespace Sendlyst\Laravel\Facades;

use Illuminate\Support\Facades\Facade;
use Sendlyst\Laravel\SendlystManager;

/**
 * @method static void track(string $name, \Illuminate\Database\Eloquent\Model|array $identity = [], array $properties = [])
 * @method static void forget(\Illuminate\Database\Eloquent\Model|string $contact)
 * @method static void identify(\Illuminate\Database\Eloquent\Model|array $contact)
 * @method static array status()
 * @method static bool enabled()
 * @method static \Sendlyst\SendlystClient client()
 *
 * @see SendlystManager
 */
class Sendlyst extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return SendlystManager::class;
    }
}
