# sendlyst/laravel

Laravel bridge for the Sendlyst SDK: install it in any Laravel app and its users (and any other models you choose) mirror into your Sendlyst workspace as contacts — a one-time backfill plus automatic ongoing sync — and you get an ergonomic `Sendlyst::track()` for events.

> **Status (Nov 2026):** speaks Sendlyst's REST API v1 (phase 1a: contacts, events, ping). Contract: [apps/sendlyst/docs/data-sync/06-rest-api-and-webhooks.md](../../apps/sendlyst/docs/data-sync/06-rest-api-and-webhooks.md). Not on Packagist or npm yet: install from this repository. Plans, subscriptions and objects come in phase 1b.

## Install

```jsonc
// composer.json of the consuming Laravel app — both path repos are needed
"repositories": [
  { "type": "path", "url": "/path/to/sendlyst/packages/sendlyst-php", "options": { "symlink": true } },
  { "type": "path", "url": "/path/to/sendlyst/packages/sendlyst-laravel", "options": { "symlink": true } }
]
```

```bash
# Pulls in sendlyst/sendlyst-php (^0.3) automatically
composer require sendlyst/laravel:^0.3
php artisan vendor:publish --tag=sendlyst-config
```

Versions come from the `"version"` field in each package's `composer.json` (both 0.3.0, matching
`SendlystClient::VERSION`). Bump all three together on a release. Drop the field once the packages
are published from their own git repositories with tags.

```dotenv
SENDLYST_API_KEY=eh_live_...            # Sendlyst: Integrations → Connect an app
SENDLYST_BASE_URL=https://your-sendlyst-host/api/v1
SENDLYST_DISPATCH=queue               # queue (recommended, needs a worker) | sync (inline HTTP)
```

Verify: `php artisan sendlyst:status`.

## Sync a model

Option 1 — trait (models you own):

```php
use Sendlyst\Laravel\Concerns\SyncsToSendlyst;

class User extends Authenticatable
{
    use SyncsToSendlyst;

    // Optional overrides:
    public function toSendlystContact(): array          // field mapping (default: id→external_id, email, name split)
    {
        return [
            'external_id' => (string) $this->id,
            'email' => $this->email,
            'first_name' => $this->first_name,
            'attributes' => ['role' => $this->role, 'tier' => $this->subscription_tier],
            'updated_at' => $this->updated_at?->toIso8601String(), // lets Sendlyst skip late, older updates
        ];
    }

    public function sendlystShouldSync(): bool          // gate rows (e.g. skip internal users)
    {
        return ! $this->is_test_account;
    }

    public function sendlystWatchedAttributes(): array  // only these changes trigger a sync
    {
        return ['email', 'first_name', 'subscription_tier', 'role'];
    }
}
```

Option 2 — config mapping (no model changes), in `config/sendlyst.php`:

```php
'sync' => [
    'models' => [
        App\Models\User::class => [
            'external_id' => 'id',
            'map' => ['email' => 'email', 'name' => 'name'], // full name, split into first/last
            'attributes' => ['role'],
        ],
    ],
],
```

Either way: `created`/`updated` push the contact (queued by default, with `created_at`/`updated_at`), and `deleted` tells Sendlyst the user is gone, so they leave the group there (`SENDLYST_ON_DELETE=delete`, the default, or `ignore`). With `SoftDeletes`, a soft delete counts as a delete and `restore()` syncs the user again. The contact row stays in Sendlyst, so an unsubscribe is never forgotten.

**List trait models in `sendlyst.sync.models` too** (numeric entry, no mapping) so the backfill can find them:

```php
'models' => [App\Models\User::class],
```

## Backfill existing data

```bash
php artisan sendlyst:sync                                  # all registered models
php artisan sendlyst:sync --model="App\Models\User"        # one model
php artisan sendlyst:sync --after-id=15000 --rpm=120       # resume + slower pacing
php artisan sendlyst:sync --dry-run                        # count without sending
```

Chunked (500/request), rate-limit aware, resumable, exits non-zero if any rows were rejected.

## "Sync existing data" from Sendlyst

Clicking **Sync existing data** on Sendlyst's Integrations page runs the backfill in your app:

- **Pushed (0.4+):** Sendlyst calls `POST /sendlyst/commands` on your app at once. The request is
  signed with the SHA-256 of your API key, so there is nothing extra to configure; the backfill runs
  on the queue (`SENDLYST_QUEUE`), so a **queue worker** must be running. The URL is `APP_URL` +
  `/sendlyst/commands` and must be reachable from Sendlyst (override with `SENDLYST_COMMANDS_URL`,
  turn off with `SENDLYST_COMMANDS=false`).
- **Polled (backup):** `sendlyst:poll` runs every minute from your scheduler and picks up any
  command the push could not deliver. Keep `schedule:run` in your cron.

A command runs once, whichever way it arrives.

## Track events

```php
use Sendlyst\Laravel\Facades\Sendlyst;

Sendlyst::track('order_shipped', $user, ['order_id' => $order->id]); // pass the model: sends external_id + email
Sendlyst::track('order_shipped', ['external_id' => (string) $user->id], ['order_id' => $order->id]);
Sendlyst::identify($user);                       // force a contact sync
Sendlyst::identify(['external_id' => 'crm-77', 'email' => 'x@y.z']);
Sendlyst::forget($user);                         // the user was deleted in your app
```

Pass the model to `track()` when you can: the event then carries the email too, so Sendlyst can create the contact even if the event job runs before the user's sync job. An event with only an `external_id` Sendlyst has never seen is rejected (`unknown_contact`).

Queued calls carry a pre-generated `event_id`, so queue retries dedupe server-side. Rejected items are logged to your app's log channel and shown in the connection's request log in Sendlyst (Integrations → the app → Request log).

## Tests

```bash
composer install && composer test
```
