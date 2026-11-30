<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Master switch
    |--------------------------------------------------------------------------
    | Disable to make every Sendlyst call a no-op (observers, facade, jobs).
    | Useful in local/test environments without a Sendlyst instance.
    */
    'enabled' => env('SENDLYST_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Credentials
    |--------------------------------------------------------------------------
    | In Sendlyst: Integrations → Connect an app. The key it shows once has
    | events:write, contacts:write and contacts:read. base_url is the
    | versioned API root, e.g. https://your-sendlyst-host/api/v1. Both are
    | required: without either one the SDK stays off rather than sending to
    | a wrong host. Queue workers read them at start, so restart them (e.g.
    | php artisan horizon:terminate) after setting or changing either.
    */
    'api_key' => env('SENDLYST_API_KEY'),
    'base_url' => env('SENDLYST_BASE_URL'),

    /*
    | Only for a key that is not tied to a group (a workspace-wide key): the
    | slug of the group to write into. Keys made by "Connect an app" carry
    | their group, so leave this empty.
    */
    'group' => env('SENDLYST_GROUP'),

    /*
    |--------------------------------------------------------------------------
    | Dispatch mode
    |--------------------------------------------------------------------------
    | queue — observer/facade calls dispatch queued jobs (recommended).
    | sync  — calls hit the Sendlyst API inline (simple setups, tinkering).
    */
    'dispatch' => env('SENDLYST_DISPATCH', 'queue'),

    'queue' => [
        'connection' => env('SENDLYST_QUEUE_CONNECTION'),
        'name' => env('SENDLYST_QUEUE', 'sendlyst'),
    ],

    /*
    |--------------------------------------------------------------------------
    | HTTP client
    |--------------------------------------------------------------------------
    */
    'timeout' => (int) env('SENDLYST_TIMEOUT', 10),
    'max_retries' => (int) env('SENDLYST_MAX_RETRIES', 3),

    /*
    |--------------------------------------------------------------------------
    | Commands from Sendlyst
    |--------------------------------------------------------------------------
    | "Sync existing data" on Sendlyst's Integrations page leaves a command for
    | this app. `sendlyst:poll` picks it up and runs the backfill; it is
    | scheduled every minute, so the app's `schedule:run` cron must be running.
    */
    'poll' => [
        'enabled' => env('SENDLYST_POLL', true),
    ],

    /*
    | Pushed commands: Sendlyst calls POST <url> (signed with a hash of the API
    | key) when someone clicks "Sync existing data", so it starts at once; the
    | backfill runs on the queue above, so a queue worker must be running.
    | The poll stays as the backup. url defaults to APP_URL + path and must be
    | reachable from Sendlyst; set SENDLYST_COMMANDS=false to stay poll-only.
    */
    'commands' => [
        'enabled' => env('SENDLYST_COMMANDS', true),
        'path' => env('SENDLYST_COMMANDS_PATH', 'sendlyst/commands'),
        'url' => env('SENDLYST_COMMANDS_URL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Set up sync from Sendlyst
    |--------------------------------------------------------------------------
    | Sendlyst's "Set up sync" lists this app's models (table and column names,
    | never values) so someone can pick what to sync and match the columns there,
    | without editing this file. Password, token, secret and similar columns,
    | and each model's $hidden ones, are never listed or read.
    |
    | models: null — every model under app/Models (and in app/ for older apps)
    |         [App\Models\User::class, ...] — only these
    |         false — none: map models below in this file only
    |
    | A model mapped under sync.models below always uses this file's mapping.
    */
    'discovery' => [
        'models' => null,
    ],

    'sync' => [

        /*
        |----------------------------------------------------------------------
        | Delete behavior
        |----------------------------------------------------------------------
        | What happens in Sendlyst when a synced model is deleted locally:
        | delete — DELETE /contacts/{external_id}: the person leaves the group
        |          in Sendlyst (the contact row is kept, so an unsubscribe is
        |          never forgotten). Soft deletes count; a restore syncs again.
        | ignore — do nothing
        */
        'on_delete' => env('SENDLYST_ON_DELETE', 'delete'),

        /*
        |----------------------------------------------------------------------
        | Backfill chunk size (max 500 — the server's batch limit)
        |----------------------------------------------------------------------
        */
        'chunk' => (int) env('SENDLYST_SYNC_CHUNK', 500),

        /*
        |----------------------------------------------------------------------
        | Synced models
        |----------------------------------------------------------------------
        | Two ways to register a model:
        |
        | 1. Add the Sendlyst\Laravel\Concerns\SyncsToSendlyst trait to the model
        |    (override toSendlystContact() / sendlystShouldSync() as needed), AND
        |    list the class here (numeric key) so sendlyst:sync can find it:
        |
        |        App\Models\User::class,
        |
        | 2. Config-only mapping for models you don't want to touch:
        |
        |        App\Models\User::class => [
        |            'external_id' => 'id',           // model attribute
        |            'map' => [                        // sendlyst field => model attribute
        |                'email' => 'email',
        |                'first_name' => 'first_name',
        |            ],
        |            'attributes' => ['role'],         // model attributes => attributes
        |            'watch' => ['marketing_opt_out'], // extra columns whose change re-syncs
        |            'unsubscribed' => 'marketing_opt_out', // set (flag or date) = email consent off
        |            'only' => ['is_active' => 1],     // sync only rows with these values
        |        ],
        |
        |    For computed values (derived attributes, consent), add
        |    sendlystContactExtras(): array to the model; it's merged over the
        |    mapping, e.g. ['attributes' => ['owns_x' => true], 'consent' => ['email' => false]].
        |    (A sync can only take consent away; Sendlyst owns turning it back on.)
        |
        | Both register the observer (created/updated/deleted) and make the
        | model part of the sendlyst:sync backfill.
        |
        | Plans, subscriptions, payments and objects are config mappings too
        | ('as' => 'plan' | 'subscription' | 'payment' | 'object:<type>'): register
        | only what your app has. Sources follow relations and take pipes
        | ('plan.amount|cents|divide:4'), references can be lookups, 'defaults'
        | sets fixed values, and 'using' names a mapper for stored billing
        | webhooks (Lemon Squeezy, WarriorPlus). See the README.
        */
        'models' => [],

        /*
        |----------------------------------------------------------------------
        | Meters (optional)
        |----------------------------------------------------------------------
        | Things people use up, from contact attributes you already send. Each
        | meter names the attribute counting usage and, if there is a cap, the
        | one holding each person's allowance. Sendlyst's group page then shows
        | how much is used and who is running out. Leave empty if your app has
        | nothing like this; Sendlyst never guesses from attribute names.
        |
        |    'credits' => ['used' => 'credits_used', 'limit' => 'credits'],
        |    'exports' => ['used' => 'exports_count'],          // no cap
        |    'minutes' => ['used' => 'minutes_used', 'limit' => 'minutes_quota', 'label' => 'Video minutes'],
        |
        | Sent to Sendlyst by sendlyst:sync and, when this list changes, by the
        | scheduled sendlyst:poll.
        */
        'meters' => [],
    ],
];
