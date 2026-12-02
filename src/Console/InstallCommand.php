<?php

namespace Sendlyst\Laravel\Console;

use Sendlyst\SendlystClient;
use Sendlyst\Laravel\SendlystManager;
use Sendlyst\Laravel\SendlystServiceProvider;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Set the app up from a handoff code (Sendlyst: Connect an app → Install → "Set up with your AI
 * tool"): swaps the one-time code for the app's API key, writes SENDLYST_API_KEY and
 * SENDLYST_BASE_URL to .env, publishes the config, then runs sendlyst:status, which checks
 * the key and lists the app's models for setup.
 *
 * The key goes straight into .env and is never printed, so it stays out of terminals, logs and
 * an AI tool's chat.
 */
class InstallCommand extends Command
{
    protected $signature = 'sendlyst:install
        {--code= : The handoff code from Sendlyst}
        {--url= : Sendlyst\'s API address, e.g. https://your-sendlyst-host/api/v1}';

    protected $description = 'Connect this app to Sendlyst with a one-time handoff code';

    public function handle(): int
    {
        $code = trim((string) $this->option('code'));
        $url = rtrim(trim((string) ($this->option('url') ?: config('sendlyst.base_url'))), '/');

        if ($code === '' || $url === '') {
            $this->error('Pass both: php artisan sendlyst:install --code=<handoff code> --url=<Sendlyst API address>');

            return self::INVALID;
        }

        if (! str_starts_with($url, 'https://') && ! str_starts_with($url, 'http://')) {
            $this->error("The API address must start with https://, got \"{$url}\".");

            return self::INVALID;
        }

        // Before the code is used: a code spent on a .env that can't be written is lost.
        $env = $this->laravel->environmentFilePath();

        if (! is_file($env) || ! is_writable($env)) {
            $this->error("Can't write {$env}. Create it (cp .env.example .env) or make it writable, then run this again.");

            return self::FAILURE;
        }

        try {
            $response = Http::acceptJson()
                ->withUserAgent('engagehub-laravel/'.SendlystServiceProvider::VERSION)
                ->timeout(15)
                ->post($url.'/handoff', ['code' => $code]);
        } catch (Throwable $e) {
            $this->error("Could not reach {$url}: {$e->getMessage()}");

            return self::FAILURE;
        }

        if (! $response->successful() || ! is_string($response->json('api_key'))) {
            $this->error((string) ($response->json('message') ?: "Sendlyst refused the code (HTTP {$response->status()})."));

            return self::FAILURE;
        }

        $key = (string) $response->json('api_key');
        $baseUrl = (string) ($response->json('base_url') ?: $url);

        $this->writeEnv($env, ['SENDLYST_API_KEY' => $key, 'SENDLYST_BASE_URL' => $baseUrl]);
        $this->components->twoColumnDetail('App', (string) $response->json('connection', '—').' · '.$response->json('group', '—'));
        $this->components->twoColumnDetail('.env', 'SENDLYST_API_KEY and SENDLYST_BASE_URL set');

        if (! is_file(config_path('sendlyst.php'))) {
            $this->callSilently('vendor:publish', ['--tag' => 'sendlyst-config']);
            $this->components->twoColumnDetail('Config', 'config/sendlyst.php published');
        }

        if ($this->laravel->configurationIsCached()) {
            $this->callSilently('config:clear');
            $this->warn('The config was cached; it is cleared now. Run php artisan config:cache again when you deploy.');
        }

        // This process read the old settings at boot: use the new ones for the check below.
        config(['sendlyst.api_key' => $key, 'sendlyst.base_url' => $baseUrl]);
        $this->laravel->forgetInstance(SendlystClient::class);
        $this->laravel->forgetInstance(SendlystManager::class);

        $this->newLine();
        $status = $this->call('sendlyst:status');

        $this->newLine();
        $this->line('Next: syncing runs in the background, so where the app is deployed it needs:');
        $this->line('  · the scheduler (cron: php artisan schedule:run every minute);');
        $this->line('  · a queue worker that listens to the "'.config('sendlyst.queue.name', 'sendlyst').'" queue.');
        $this->line('Restart queue workers so they read the new .env (php artisan horizon:terminate or queue:restart).');
        $this->line('Then go back to Sendlyst and choose what to sync.');

        return $status;
    }

    /**
     * Set each KEY=value: replace the line when it is there, else add it at the end.
     *
     * @param  array<string, string>  $values
     */
    private function writeEnv(string $path, array $values): void
    {
        $contents = (string) file_get_contents($path);

        foreach ($values as $name => $value) {
            $line = $name.'='.$value;
            $pattern = '/^'.preg_quote($name, '/').'=.*$/m';

            $contents = preg_match($pattern, $contents) === 1
                ? (string) preg_replace($pattern, str_replace(['\\', '$'], ['\\\\', '\\$'], $line), $contents, 1)
                : rtrim($contents, "\n")."\n".$line."\n";
        }

        file_put_contents($path, $contents);
    }
}
