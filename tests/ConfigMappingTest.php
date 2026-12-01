<?php

namespace Sendlyst\Laravel\Tests;

use Sendlyst\Laravel\Jobs\SyncContactToSendlyst;
use Sendlyst\Laravel\Tests\Support\PlainUser;
use Illuminate\Support\Facades\Queue;

class ConfigMappingTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('sendlyst.sync.models', [
            PlainUser::class => [
                'external_id' => 'id',
                'map' => ['email' => 'email', 'first_name' => 'name'],
                'attributes' => ['role'],
                'unsubscribed' => 'unsubscribed_at',
            ],
        ]);
    }

    public function test_config_mapped_model_syncs_without_the_trait(): void
    {
        Queue::fake();

        PlainUser::create(['name' => 'Jane', 'email' => 'jane@example.com', 'role' => 'admin']);

        Queue::assertPushed(SyncContactToSendlyst::class, function (SyncContactToSendlyst $job): bool {
            return array_diff_key($job->contact, ['created_at' => 1, 'updated_at' => 1]) === [
                'external_id' => '1',
                'email' => 'jane@example.com',
                'first_name' => 'Jane',
                'attributes' => ['role' => 'admin'],
            ];
        });
    }

    public function test_an_attribute_can_be_sent_under_a_shared_name(): void
    {
        Queue::fake();
        // This app calls it "plan"; Sendlyst's shared name is "tier". "role" keeps its own name.
        config()->set('sendlyst.sync.models.'.PlainUser::class.'.attributes', ['role', 'tier' => 'plan']);

        $user = PlainUser::create(['email' => 'jane@example.com', 'role' => 'admin', 'plan' => 'pro']);

        Queue::assertPushed(SyncContactToSendlyst::class, fn (SyncContactToSendlyst $job): bool => $job->contact['attributes'] === ['role' => 'admin', 'tier' => 'pro']);

        // The column behind the shared name is what is watched.
        $user->update(['plan' => 'business']);
        Queue::assertPushed(SyncContactToSendlyst::class, 2);
    }

    public function test_unmapped_attribute_changes_are_skipped(): void
    {
        Queue::fake();

        $user = PlainUser::create(['email' => 'jane@example.com']);
        Queue::assertPushed(SyncContactToSendlyst::class, 1);

        $user->update(['plan' => 'pro']);
        Queue::assertPushed(SyncContactToSendlyst::class, 1);

        $user->update(['role' => 'admin']);
        Queue::assertPushed(SyncContactToSendlyst::class, 2);
    }

    public function test_the_apps_opt_out_column_turns_email_consent_off(): void
    {
        Queue::fake();

        $user = PlainUser::create(['email' => 'jane@example.com']);
        Queue::assertPushed(SyncContactToSendlyst::class, fn ($job) => ! isset($job->contact['consent']));

        $user->update(['unsubscribed_at' => now()]);
        Queue::assertPushed(SyncContactToSendlyst::class, 2);
        Queue::assertPushed(SyncContactToSendlyst::class, fn ($job) => ($job->contact['consent'] ?? null) === ['email' => false]);
    }
}
