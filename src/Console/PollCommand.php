<?php

namespace Sendlyst\Laravel\Console;

use Sendlyst\SendlystClient;
use Sendlyst\Laravel\CommandRunner;
use Sendlyst\Laravel\SendlystManager;
use Illuminate\Console\Command;
use Throwable;

/**
 * Checks in with Sendlyst and runs any command left for this app, such as
 * "Sync existing data" from the Integrations page. When Sendlyst can reach the
 * app it pushes the command to POST /sendlyst/commands at once; this poll is
 * the backup for when it cannot (and for apps with commands turned off).
 *
 * The service provider schedules it every minute (sendlyst.poll.enabled), so
 * a running `schedule:run` cron is all an app needs. `--watch` keeps polling in
 * the foreground for local testing without the scheduler.
 */
class PollCommand extends Command
{
    protected $signature = 'sendlyst:poll
        {--watch : Keep polling until stopped (local testing without the scheduler)}
        {--interval=30 : Seconds between polls with --watch}';

    protected $description = 'Check in with Sendlyst and run any command it left for this app (e.g. "Sync existing data")';

    public function handle(SendlystManager $sendlyst, SendlystClient $client): int
    {
        if (! $sendlyst->enabled()) {
            $this->error('Sendlyst is disabled or SENDLYST_API_KEY is missing.');

            return self::FAILURE;
        }

        if (! $this->option('watch')) {
            return $this->pollOnce($sendlyst, $client);
        }

        $interval = max(5, (int) $this->option('interval'));
        $this->info("Polling Sendlyst every {$interval}s. Ctrl+C to stop.");

        while (true) { // @phpstan-ignore while.alwaysTrue
            $this->pollOnce($sendlyst, $client);
            sleep($interval);
        }
    }

    private function pollOnce(SendlystManager $sendlyst, SendlystClient $client): int
    {
        try {
            // Meters changed in config since the last send: tell Sendlyst.
            if ($sendlyst->describe()) {
                $this->line('Sent meters to Sendlyst.', verbosity: 'v');
            }
        } catch (Throwable $e) {
            $this->warn('Could not send meters to Sendlyst: '.$e->getMessage());
        }

        try {
            $command = $client->connection()['pending_command'] ?? null;
        } catch (Throwable $e) {
            $this->error('Sendlyst check-in failed: '.$e->getMessage());

            return self::FAILURE;
        }

        if (! is_array($command) || ! isset($command['id'], $command['type'])) {
            $this->line('No pending command.', verbosity: 'v');

            return self::SUCCESS;
        }

        $result = $this->laravel->make(CommandRunner::class)->run(
            ['id' => (string) $command['id'], 'type' => (string) $command['type']],
            $this->output,
        );

        if ($result === 'unknown') {
            $this->warn("Unknown command type \"{$command['type']}\"; update sendlyst/laravel.");
        }

        return $result === 'failed' ? self::FAILURE : self::SUCCESS;
    }
}
