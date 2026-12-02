<?php

namespace Sendlyst\Laravel\Console;

use Sendlyst\Exceptions\SendlystException;
use Sendlyst\Laravel\Checkin;
use Sendlyst\Laravel\Discovery;
use Sendlyst\Laravel\SendlystManager;
use Illuminate\Console\Command;
use Throwable;

/**
 * Connectivity check: verifies the configured key against GET /ping and
 * prints what it is allowed to do, then checks in once (lists the app's tables).
 */
class StatusCommand extends Command
{
    protected $signature = 'sendlyst:status';

    protected $description = 'Verify the Sendlyst connection and show the API key\'s group, connection and scopes';

    protected $aliases = ['sendlyst:test'];

    public function handle(SendlystManager $sendlyst): int
    {
        if (! $sendlyst->enabled()) {
            $this->error($sendlyst->disabledReason());

            return self::FAILURE;
        }

        try {
            $info = $sendlyst->status();
        } catch (SendlystException $e) {
            $this->error('Sendlyst connection failed: '.$e->getMessage());
            $this->line('base_url: '.config('sendlyst.base_url'));

            return self::FAILURE;
        }

        $this->components->twoColumnDetail('Group', (string) ($info['group']['name'] ?? '—').' ('.($info['group']['slug'] ?? '—').')');
        $this->components->twoColumnDetail('Connection', (string) ($info['connection']['name'] ?? '—').' · '.($info['connection']['environment'] ?? '—'));
        $this->components->twoColumnDetail('API key', (string) ($info['key']['name'] ?? '—').' ('.($info['key']['prefix'] ?? '—').'…)');
        $this->components->twoColumnDetail('Scopes', implode(', ', (array) ($info['scopes'] ?? [])) ?: '—');
        $this->components->twoColumnDetail('Base URL', (string) config('sendlyst.base_url'));
        $this->components->twoColumnDetail('Dispatch', (string) config('sendlyst.dispatch'));

        $this->info('Connection OK.');

        // One check-in too: the app lists its tables for "Set up sync" in Sendlyst, takes a new
        // mapping, and answers a waiting preview or survey, so setup goes on without the scheduler.
        try {
            $this->laravel->make(Checkin::class)->run(describe: true);
            $this->components->twoColumnDetail('Tables listed', (string) count($this->laravel->make(Discovery::class)->models()));
        } catch (Throwable $e) {
            $this->warn('Could not check in: '.$e->getMessage());
        }

        return self::SUCCESS;
    }
}
