<?php

namespace Sendlyst\Laravel\Console;

use Sendlyst\Dto\SyncResult;
use Sendlyst\Exceptions\RateLimitException;
use Sendlyst\Laravel\SendlystManager;
use Sendlyst\Laravel\Jobs\SyncContactToSendlyst;
use Sendlyst\Laravel\Jobs\SyncRecordToSendlyst;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * One-time (or resumable) backfill: pushes every existing row of the
 * registered models into Sendlyst (contacts, plans, subscriptions, objects),
 * in rate-limit-aware batches. Plans and contacts go first, so subscriptions
 * and objects find them. Sendlyst records no change events for a backfill
 * unless --with-events is given.
 */
class SyncCommand extends Command
{
    protected $signature = 'sendlyst:sync
        {--model=* : Model class(es) to backfill (default: config sendlyst.sync.models)}
        {--after-id=0 : Resume after this primary key value}
        {--chunk= : Rows per request (default config sendlyst.sync.chunk, max 500)}
        {--rpm=300 : Max requests per minute (0 = no pacing)}
        {--queue : Dispatch queued jobs instead of syncing inline}
        {--dry-run : Report what would be synced without sending anything}
        {--with-events : Let Sendlyst record change events (contact_created, trial_started...) for these rows}';

    protected $description = 'Backfill existing rows of the registered models into Sendlyst';

    private int $created = 0;

    private int $updated = 0;

    private int $rejected = 0;

    /** Rows of every model to go through, and how many have been. For sendlyst:poll's progress. */
    private int $total = 0;

    private int $done = 0;

    /** @var array<string, int> rejected items by "kind:code", e.g. "subscription:unknown_contact" */
    private array $reasons = [];

    /** @var array<string, array{created: int, updated: int, rejected: int, left_out: int}> the same counts per kind (contact, plan, subscription, payment); left_out: rows this app does not sync (shouldSync, 'only') */
    private array $kinds = [];

    /** @var (\Closure(array<string, mixed>): void)|null called after each chunk */
    private ?\Closure $progress = null;

    /** The row being turned into a payload, so a failure can say where it happened. */
    private ?string $at = null;

    public function handle(SendlystManager $sendlyst): int
    {
        if (! $sendlyst->enabled() && ! $this->option('dry-run')) {
            $this->error($sendlyst->disabledReason());

            return self::FAILURE;
        }

        /** @var list<class-string<Model>> $models */
        $models = $this->option('model') ?: $sendlyst->configuredModels();

        if ($models === []) {
            $this->error('Nothing to sync: pass --model="App\\Models\\User" or register models in config/sendlyst.php (sendlyst.sync.models).');

            return self::FAILURE;
        }

        $chunk = min((int) ($this->option('chunk') ?: config('sendlyst.sync.chunk', 500)), 500);

        foreach ($models as $class) {
            if (! class_exists($class)) {
                $this->error("Model {$class} does not exist.");

                return self::FAILURE;
            }
        }

        if (! $this->option('dry-run')) {
            try {
                if ($sendlyst->describe(force: true)) {
                    $this->line('Sent '.count($sendlyst->meters()).' meter(s) to Sendlyst.');
                }
            } catch (Throwable $e) {
                $this->warn('Could not send meters to Sendlyst: '.$e->getMessage());
            }
        }

        $afterId = (int) $this->option('after-id');
        $this->total = array_sum(array_map(
            fn (string $class): int => $class::query()->when($afterId > 0, fn ($q) => $q->where((new $class)->getKeyName(), '>', $afterId))->count(),
            $models,
        ));

        // Plans and people before what refers to them.
        usort($models, fn (string $a, string $b) => $this->rank($sendlyst, $a) <=> $this->rank($sendlyst, $b));

        foreach ($models as $class) {
            $this->syncModel($sendlyst, $class, $chunk);
        }

        $this->newLine();
        $this->info("Done: {$this->created} created, {$this->updated} updated, {$this->rejected} rejected.");

        if ($this->rejected > 0) {
            $this->warn('Some items were rejected — see the errors above (and Sendlyst\'s ingest log).');
        }

        return $this->rejected > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Counts from the last run, for callers such as sendlyst:poll.
     *
     * @return array{created: int, updated: int, rejected: int}
     */
    public function totals(): array
    {
        return ['created' => $this->created, 'updated' => $this->updated, 'rejected' => $this->rejected];
    }

    /**
     * Where the run is: rows done out of all rows, and why items were rejected.
     *
     * @return array{total: int, done: int, reasons: array<string, int>, kinds: array<string, array{created: int, updated: int, rejected: int, left_out: int}>}
     */
    public function progress(): array
    {
        return ['total' => $this->total, 'done' => $this->done, 'reasons' => $this->reasons, 'kinds' => $this->kinds];
    }

    /** @param  \Closure(array<string, mixed>): void  $callback  called after each chunk with totals() + progress() */
    public function onProgress(\Closure $callback): void
    {
        $this->progress = $callback;
    }

    /** Where the last run was when it stopped: "App\Models\Order, id 42", or null. */
    public function at(): ?string
    {
        return $this->at;
    }

    /**
     * @param  class-string<Model>  $class
     */
    private function syncModel(SendlystManager $sendlyst, string $class, int $chunk): void
    {
        $model = new $class;
        $keyName = $model->getKeyName();
        $afterId = (int) $this->option('after-id');

        $query = $class::query();

        if ($afterId > 0) {
            $query->where($keyName, '>', $afterId);
        }

        $kind = $sendlyst->kindOf($class);
        $total = (clone $query)->count();
        $this->components->info("Syncing {$class} as {$kind}: {$total} rows".($afterId > 0 ? " (after {$keyName} {$afterId})" : ''));

        if ($total === 0) {
            return;
        }

        $bar = $this->output->createProgressBar($total);

        $this->at = $class;

        $query->orderBy($keyName)->chunkById($chunk, function (Collection $rows) use ($sendlyst, $keyName, $bar, $kind, $class): void {
            $payloads = $rows
                ->filter(fn (Model $row): bool => $sendlyst->shouldSync($row))
                ->map(function (Model $row) use ($sendlyst, $keyName, $class): array {
                    $this->at = "{$class}, {$keyName} ".$row->getKey();

                    return $sendlyst->recordPayload($row);
                })
                // Not a record: a logged webhook that moved no money, a payment with no amount.
                ->filter(fn (array $payload): bool => ($payload['external_id'] ?? '') !== '')
                ->values()
                ->all();

            // Rows this app leaves out (staff, test rows): counted per kind, never sent.
            $this->kinds[$kind] ??= ['created' => 0, 'updated' => 0, 'rejected' => 0, 'left_out' => 0];
            $this->kinds[$kind]['left_out'] += count($rows) - count($payloads);

            if ($payloads !== [] && ! $this->option('dry-run')) {
                $this->option('queue')
                    ? $this->dispatchJobs($kind, $payloads)
                    : $this->report($this->sendChunk($sendlyst, $kind, $payloads), $kind);
            }

            $this->done += count($rows);

            if ($this->progress !== null) {
                ($this->progress)($this->totals() + $this->progress());
            }

            $bar->advance(count($rows));
            $lastId = $rows->last()?->getAttribute($keyName);
            $bar->setMessage("last {$keyName}: {$lastId}");

            $this->pace();
        }, $keyName);

        $bar->finish();
        $this->newLine();
    }

    /**
     * @param  list<array<string, mixed>>  $payloads
     */
    private function sendChunk(SendlystManager $sendlyst, string $kind, array $payloads): SyncResult
    {
        $send = fn (): SyncResult => $kind === 'contact'
            ? $sendlyst->client()->contacts()->upsertBatch($payloads, $this->backfill())
            : $sendlyst->resource($kind)->upsertBatch($payloads, $this->backfill());

        try {
            return $send();
        } catch (RateLimitException $e) {
            // The client already retried; wait the server's word and give
            // the chunk one more chance before bailing out loudly.
            $wait = $e->retryAfter() ?? 60;
            $this->warn("Rate limited — waiting {$wait}s before retrying this chunk.");
            sleep($wait);

            return $send();
        }
    }

    private function backfill(): bool
    {
        return ! $this->option('with-events');
    }

    private function rank(SendlystManager $sendlyst, string $class): int
    {
        $kind = $sendlyst->kindOf($class);

        return SendlystManager::KIND_ORDER[str_starts_with($kind, 'object:') ? 'object' : $kind] ?? 9;
    }

    /**
     * @param  list<array<string, mixed>>  $payloads
     */
    private function dispatchJobs(string $kind, array $payloads): void
    {
        foreach ($payloads as $payload) {
            ($kind === 'contact'
                ? SyncContactToSendlyst::dispatch($payload, $this->backfill())
                : SyncRecordToSendlyst::dispatch($kind, $payload, $this->backfill()))
                ->onConnection(config('sendlyst.queue.connection'))
                ->onQueue(config('sendlyst.queue.name'));
        }
    }

    private function report(SyncResult $result, string $kind): void
    {
        $this->created += $result->created;
        $this->updated += $result->updated;
        $this->rejected += $result->rejected;

        $this->kinds[$kind] ??= ['created' => 0, 'updated' => 0, 'rejected' => 0, 'left_out' => 0];
        $this->kinds[$kind]['created'] += $result->created;
        $this->kinds[$kind]['updated'] += $result->updated;
        $this->kinds[$kind]['rejected'] += $result->rejected;

        foreach ($result->rejectedItems() as $item) {
            $code = (string) ($item->errors[0]['code'] ?? 'other');
            $this->reasons["{$kind}:{$code}"] = ($this->reasons["{$kind}:{$code}"] ?? 0) + 1;

            $this->newLine();
            $this->warn("  rejected [{$item->identity}]: ".json_encode($item->errors));
        }
    }

    private function pace(): void
    {
        $rpm = (int) $this->option('rpm');

        if ($rpm > 0 && ! $this->option('dry-run') && ! $this->option('queue')) {
            usleep((int) (60_000_000 / $rpm));
        }
    }
}
