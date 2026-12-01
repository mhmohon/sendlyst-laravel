<?php

namespace Sendlyst\Laravel;

use Sendlyst\SendlystClient;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * One check-in with Sendlyst, from the scheduled sendlyst:poll or a pushed "checkin" command:
 *
 * 1. tell Sendlyst what this app has (meters, and the models "Set up sync" may offer);
 * 2. read the connection: keep a new mapping chosen in Sendlyst, answer a preview it asked for;
 * 3. hand back the connection, whose pending command (a backfill) the caller runs.
 */
class Checkin
{
    /** Models are listed again at most this often, unless Sendlyst asks. */
    private const DESCRIBE_SECONDS = 600;

    public const PREVIEW_ROWS = 5;

    public function __construct(
        private readonly SendlystManager $sendlyst,
        private readonly SendlystClient $client,
        private readonly Discovery $discovery,
        private readonly RemoteMapping $mapping,
    ) {}

    /**
     * @return array<string, mixed> the connection as GET /connection returned it
     */
    public function run(bool $describe = false): array
    {
        $this->describe($describe);

        $connection = $this->client->connection();

        $mapping = $connection['mapping'] ?? null;
        if (is_array($mapping) && isset($mapping['version']) && (int) $mapping['version'] !== RemoteMapping::version()) {
            $problems = $this->mapping->store((int) $mapping['version'], (array) ($mapping['models'] ?? []), (array) ($mapping['takeover'] ?? []));
            // Say which mapping is in use (and what was refused), so Sendlyst can show it.
            $this->describe(true, $problems);
        } elseif (! empty($connection['describe'])) {
            $this->describe(true);
        }

        $preview = $connection['preview'] ?? null;
        if (is_array($preview) && isset($preview['id'], $preview['class']) && Cache::add('sendlyst:preview:'.$preview['id'], true, 3600)) {
            $this->client->request('POST', '/connection/previews', ['id' => (string) $preview['id']] + $this->preview($preview));
        }

        // 0.7+: summaries for "Check what we found" (values with counts, date spans), never rows of people.
        $survey = $connection['survey'] ?? null;
        if (is_array($survey) && isset($survey['id']) && Cache::add('sendlyst:survey:'.$survey['id'], true, 3600)) {
            try {
                $answer = app(Survey::class)->answer((array) ($survey['ask'] ?? []));
            } catch (Throwable $e) {
                $answer = ['error' => mb_substr($e->getMessage(), 0, 500)];
            }

            $this->client->request('POST', '/connection/surveys', ['id' => (string) $survey['id']] + $answer);
        }

        return $connection;
    }

    /**
     * Rows of the asked model as Sendlyst would receive them under the proposed mapping.
     *
     * @param  array<string, mixed>  $request  {class, models: class => mapping}
     * @return array{rows?: list<array<string, mixed>>, error?: string}
     */
    public function preview(array $request): array
    {
        $class = (string) $request['class'];
        [$valid, $problems] = $this->mapping->check((array) ($request['models'] ?? []));

        try {
            return $this->sendlyst->withMapping($valid, function () use ($class, $problems): array {
                // A model this app's config/sendlyst.php maps previews under that mapping.
                if (! in_array($class, $this->sendlyst->configuredModels(), true)) {
                    return ['error' => $problems[0] ?? "{$class} has no mapping to preview."];
                }

                /** @var Model $model */
                $model = new $class;
                $rows = [];

                foreach ($class::query()->orderByDesc($model->getKeyName())->limit(50)->cursor() as $row) {
                    if (! $this->sendlyst->shouldSync($row)) {
                        continue;
                    }

                    $rows[] = $this->sendlyst->recordPayload($row);

                    if (count($rows) === self::PREVIEW_ROWS) {
                        break;
                    }
                }

                return ['rows' => $rows];
            }, array_values(array_map('strval', (array) ($request['takeover'] ?? []))));
        } catch (Throwable $e) {
            return ['error' => mb_substr($e->getMessage(), 0, 500)];
        }
    }

    /**
     * PUT /connection/schema. Every few minutes (or when $force): meters, the models "Set up
     * sync" may offer and the mapping in use, which also tells Sendlyst the app is alive. In
     * between, only when the meters in config changed.
     *
     * @param  list<string>  $problems  models of a new mapping that were refused
     */
    public function describe(bool $force = false, array $problems = []): bool
    {
        if (! $this->sendlyst->enabled()) {
            return false;
        }

        $key = 'sendlyst:schema:'.substr(sha1((string) config('sendlyst.api_key').'|'.config('sendlyst.base_url')), 0, 16);
        $meters = $this->sendlyst->meters();
        $hash = sha1((string) json_encode($meters));

        if ($force || Cache::add($key.':models-at', time(), self::DESCRIBE_SECONDS)) {
            $models = $this->discovery->models();

            // Something to offer or a mapping to confirm: the full schema.
            if ($models !== [] || RemoteMapping::version() > 0 || $problems !== []) {
                $this->client->describe([
                    'meters' => $meters,
                    'models' => $models,
                    'mapping' => ['version' => RemoteMapping::version(), 'problems' => $problems],
                ]);
                Cache::forever($key, $hash);

                return true;
            }
        }

        // Meters only: sent when they changed; an app that never declared any sends nothing.
        $sent = Cache::get($key);

        if (($sent === null && $meters === []) || (! $force && $sent === $hash)) {
            return false;
        }

        $this->client->describe(['meters' => $meters]);
        Cache::forever($key, $hash);

        return true;
    }
}
