<?php

namespace Sendlyst\Laravel\Tests;

use Sendlyst\Laravel\SendlystManager;
use Sendlyst\Laravel\Jobs\SyncContactToSendlyst;

/** Without SENDLYST_BASE_URL the SDK stays off and says why, instead of sending to a placeholder host. */
class MissingBaseUrlTest extends TestCase
{
    public function test_the_package_default_has_no_base_url(): void
    {
        $defaults = require __DIR__.'/../config/sendlyst.php';

        $this->assertNull($defaults['base_url']);
    }

    public function test_a_missing_base_url_turns_the_sdk_off_and_names_the_setting(): void
    {
        config()->set('sendlyst.base_url', null);
        $manager = app(SendlystManager::class);

        $this->assertFalse($manager->enabled());
        $this->assertSame('SENDLYST_BASE_URL', $manager->missingSetting());

        $this->artisan('sendlyst:status')
            ->expectsOutputToContain('SENDLYST_BASE_URL is not set')
            ->assertFailed();
    }

    public function test_a_queued_sync_in_a_worker_without_the_url_fails_with_that_message(): void
    {
        config()->set('sendlyst.base_url', '');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('SENDLYST_BASE_URL is not set');

        app()->call([new SyncContactToSendlyst(['external_id' => '711', 'email' => 'a@b.test']), 'handle']);
    }
}
