<?php

namespace Sendlyst\Laravel\Jobs;

use Sendlyst\Laravel\SendlystManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * A subscription or object was deleted in your app. Idempotent; an id Sendlyst
 * never knew is not an error.
 */
class DeleteRecordFromSendlyst implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public string $kind, public string $externalId) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(SendlystManager $sendlyst): void
    {
        $sendlyst->ensureConfigured();

        $sendlyst->resource($this->kind)->delete($this->externalId);
    }
}
