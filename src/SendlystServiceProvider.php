<?php

namespace Sendlyst\Laravel;

use Sendlyst\Config;
use Sendlyst\SendlystClient;
use Sendlyst\Laravel\Console\InstallCommand;
use Sendlyst\Laravel\Console\PollCommand;
use Sendlyst\Laravel\Console\StatusCommand;
use Sendlyst\Laravel\Console\SyncCommand;
use Sendlyst\Laravel\Http\CommandController;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;

class SendlystServiceProvider extends ServiceProvider
{
    /**
     * This package's version, sent as "sendlyst-laravel/<version>" so Sendlyst knows what the app
     * can do (renames and cases need 0.7). Before 0.7 the PHP client's version was sent here by mistake.
     */
    public const VERSION = '0.10.0';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/sendlyst.php', 'sendlyst');

        $this->app->singleton(SendlystClient::class, function (Application $app): SendlystClient {
            $config = $app['config']['sendlyst'];

            return new SendlystClient(new Config(
                apiKey: (string) ($config['api_key'] ?? ''),
                baseUrl: (string) ($config['base_url'] ?? ''),
                timeout: (int) ($config['timeout'] ?? 10),
                maxRetries: (int) ($config['max_retries'] ?? 3),
                group: ($config['group'] ?? null) ?: null,
                userAgent: 'engagehub-laravel/'.self::VERSION,
                commandUrl: self::commandUrl($config),
            ));
        });

        $this->app->singleton(SendlystManager::class);
    }

    /**
     * Where Sendlyst can push commands to this app, or null when they are off.
     *
     * @param  array<string, mixed>  $config
     */
    public static function commandUrl(array $config): ?string
    {
        if (! ($config['commands']['enabled'] ?? true)) {
            return null;
        }

        $url = $config['commands']['url'] ?? null;

        if (is_string($url) && $url !== '') {
            return $url;
        }

        $app = rtrim((string) config('app.url'), '/');

        return $app === '' ? null : $app.'/'.ltrim((string) ($config['commands']['path'] ?? 'sendlyst/commands'), '/');
    }

    public function boot(): void
    {
        // No web middleware: the request is signed, and there is no session or CSRF token.
        if (config('sendlyst.commands.enabled', true)) {
            $this->app['router']->post(
                ltrim((string) config('sendlyst.commands.path', 'sendlyst/commands'), '/'),
                CommandController::class,
            )->name('sendlyst.commands');
        }

        $this->publishes([
            __DIR__.'/../config/sendlyst.php' => config_path('sendlyst.php'),
        ], 'sendlyst-config');

        if ($this->app->runningInConsole()) {
            $this->commands([SyncCommand::class, StatusCommand::class, PollCommand::class, InstallCommand::class]);

            // "Sync existing data" in Sendlyst waits for this check-in.
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                if (config('sendlyst.poll.enabled', true) && config('sendlyst.enabled', true)) {
                    $schedule->command('sendlyst:poll')
                        ->everyMinute()
                        ->withoutOverlapping(120)
                        ->runInBackground();
                }
            });
        }

        // Config-registered models get the observer without needing the
        // trait (trait models register themselves in bootSyncsToSendlyst).
        foreach ($this->app->make(SendlystManager::class)->configuredModels() as $class) {
            if (class_exists($class) && ! in_array(
                Concerns\SyncsToSendlyst::class,
                class_uses_recursive($class),
                true,
            )) {
                $class::observe(SendlystModelObserver::class);
            }
        }

        // Tables mapped attributes are read from: a change there syncs their person again.
        foreach (array_keys($this->app->make(SendlystManager::class)->relatedWatchers()) as $class) {
            if (class_exists($class) && is_subclass_of($class, Model::class)) {
                $class::observe(RelatedModelObserver::class);
            }
        }
    }
}
