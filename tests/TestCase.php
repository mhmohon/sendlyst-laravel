<?php

namespace Sendlyst\Laravel\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Sendlyst\Config;
use Sendlyst\Laravel\SendlystManager;
use Sendlyst\Laravel\SendlystServiceProvider;
use Sendlyst\Laravel\Tests\Support\FakeTransport;
use Sendlyst\SendlystClient;

abstract class TestCase extends \Orchestra\Testbench\TestCase
{
    protected FakeTransport $transport;

    protected function getPackageProviders($app): array
    {
        return [SendlystServiceProvider::class];
    }

    protected function getPackageAliases($app): array
    {
        return ['Sendlyst' => \Sendlyst\Laravel\Facades\Sendlyst::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('sendlyst.api_key', 'eh_test_key');
        $app['config']->set('sendlyst.base_url', 'https://sendlyst.test/api/v1');
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Route all SDK HTTP through the fake; the manager singleton must
        // be rebuilt against the re-bound client.
        $this->transport = new FakeTransport;
        $this->app->singleton(SendlystClient::class, fn (): SendlystClient => new SendlystClient(
            new Config(apiKey: 'eh_test_key', baseUrl: 'https://sendlyst.test/api/v1'),
            $this->transport,
            retrySleeper: static fn () => null,
        ));
        $this->app->forgetInstance(SendlystManager::class);

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('role')->nullable();
            $table->string('plan')->nullable();
            $table->timestamp('unsubscribed_at')->nullable();
            $table->timestamps();
        });

        Support\SyncedUser::$syncGate = true;
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('users');

        parent::tearDown();
    }
}
