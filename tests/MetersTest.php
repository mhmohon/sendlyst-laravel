<?php

namespace Sendlyst\Laravel\Tests;

use Sendlyst\Laravel\SendlystManager;
use InvalidArgumentException;

/** sendlyst.sync.meters: declared to Sendlyst via PUT /connection/schema. */
class MetersTest extends TestCase
{
    public function test_meters_are_normalized_with_a_label_and_an_optional_limit(): void
    {
        config()->set('sendlyst.sync.meters', [
            'credits' => ['used' => 'credits_used', 'limit' => 'credits'],
            'video_minutes' => 'minutes_used',
        ]);

        $this->assertSame([
            ['used' => 'credits_used', 'limit' => 'credits', 'label' => 'Credits'],
            ['used' => 'minutes_used', 'limit' => null, 'label' => 'Video Minutes'],
        ], $this->app->make(SendlystManager::class)->meters());
    }

    public function test_a_meter_without_used_is_a_config_error(): void
    {
        config()->set('sendlyst.sync.meters', ['credits' => ['limit' => 'credits']]);

        $this->expectException(InvalidArgumentException::class);

        $this->app->make(SendlystManager::class)->meters();
    }

    public function test_an_app_without_meters_sends_nothing(): void
    {
        $this->assertFalse($this->app->make(SendlystManager::class)->describe(force: true));
        $this->assertSame([], $this->transport->requests);
    }

    public function test_meters_are_sent_once_and_again_when_they_change(): void
    {
        $this->transport->queueJson(200, ['ok' => true, 'meters' => 1]);
        config()->set('sendlyst.sync.meters', ['credits' => ['used' => 'credits_used', 'limit' => 'credits']]);
        $sendlyst = $this->app->make(SendlystManager::class);

        $this->assertTrue($sendlyst->describe());
        $this->assertSame('PUT', $this->transport->requests[0]['method']);
        $this->assertStringEndsWith('/connection/schema', $this->transport->requests[0]['url']);
        $this->assertSame(['meters' => [['used' => 'credits_used', 'limit' => 'credits', 'label' => 'Credits']]], $this->transport->lastJson());

        $this->assertFalse($sendlyst->describe(), 'unchanged: not sent again');

        // Removing every meter clears them in Sendlyst.
        config()->set('sendlyst.sync.meters', []);
        $this->assertTrue($sendlyst->describe());
        $this->assertSame(['meters' => []], $this->transport->lastJson());
        $this->assertCount(2, $this->transport->requests);
    }
}
