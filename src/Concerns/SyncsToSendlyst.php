<?php

namespace Sendlyst\Laravel\Concerns;

use Sendlyst\Laravel\SendlystManager;
use Sendlyst\Laravel\SendlystModelObserver;

/**
 * Add to any Eloquent model to mirror it into Sendlyst as a contact on
 * created/updated/deleted (and restored, with SoftDeletes). Override toSendlystContact() to control the field
 * mapping, sendlystShouldSync() to gate rows, and sendlystWatchedAttributes()
 * to limit which attribute changes trigger a sync.
 *
 * Also list the model in config('sendlyst.sync.models') so the sendlyst:sync
 * backfill command can find it.
 */
trait SyncsToSendlyst
{
    public static function bootSyncsToSendlyst(): void
    {
        // Direct hook registration instead of static::observe(): observe()
        // instantiates the model, which Laravel forbids mid-boot.
        static::created(static fn ($model) => app(SendlystModelObserver::class)->created($model));
        static::updated(static fn ($model) => app(SendlystModelObserver::class)->updated($model));
        static::deleted(static fn ($model) => app(SendlystModelObserver::class)->deleted($model));

        if (method_exists(static::class, 'restored')) {
            static::restored(static fn ($model) => app(SendlystModelObserver::class)->restored($model));
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toSendlystContact(): array
    {
        return app(SendlystManager::class)->defaultContactPayload($this);
    }

    public function sendlystShouldSync(): bool
    {
        return true;
    }
}
