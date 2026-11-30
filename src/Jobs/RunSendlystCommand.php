<?php

namespace Sendlyst\Laravel\Jobs;

use Sendlyst\Laravel\CommandRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** A command Sendlyst pushed to POST /sendlyst/commands, run off the request. */
class RunSendlystCommand implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** A backfill of a large app can take a while; it reports its own progress. */
    public int $timeout = 3600;

    public int $tries = 1;

    /** @param  array{id: string, type: string}  $command */
    public function __construct(public array $command) {}

    public function handle(CommandRunner $runner): void
    {
        app(\Sendlyst\Laravel\SendlystManager::class)->ensureConfigured();

        $runner->run($this->command);
    }
}
