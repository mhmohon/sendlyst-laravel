<?php

namespace Sendlyst\Laravel\Http;

use Sendlyst\Laravel\Jobs\RunSendlystCommand;
use Sendlyst\Webhooks\WebhookSignature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /sendlyst/commands: Sendlyst asks this app to run a command now
 * ("Sync existing data"), instead of waiting for the next `sendlyst:poll`.
 *
 * Signed like Sendlyst's webhooks (EngageHub-Signature: t=…,v1=…). The secret
 * is the SHA-256 of this app's API key: Sendlyst keeps only that hash, and the
 * app can compute it, so there is nothing extra to configure.
 *
 * The work goes on the queue; the response only says it was accepted.
 */
class CommandController
{
    public function __invoke(Request $request): JsonResponse
    {
        $key = (string) config('sendlyst.api_key');

        if (! config('sendlyst.enabled', true) || ! config('sendlyst.commands.enabled', true) || $key === '') {
            return response()->json(['message' => 'Commands are disabled.'], 404);
        }

        $body = $request->getContent();

        if (! WebhookSignature::isValid($body, (string) $request->header('EngageHub-Signature', ''), hash('sha256', $key))) {
            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $command = json_decode($body, true);

        if (! is_array($command) || ! is_string($command['id'] ?? null) || ! is_string($command['type'] ?? null)) {
            return response()->json(['message' => 'Malformed command.'], 422);
        }

        if (! in_array($command['type'], ['backfill', 'checkin'], true)) {
            return response()->json(['message' => "Unknown command type \"{$command['type']}\"; update sendlyst/laravel."], 422);
        }

        RunSendlystCommand::dispatch(['id' => $command['id'], 'type' => $command['type']])
            ->onConnection(config('sendlyst.queue.connection'))
            ->onQueue(config('sendlyst.queue.name'));

        return response()->json(['accepted' => true], 202);
    }
}
