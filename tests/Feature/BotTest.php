<?php

declare(strict_types=1);

use Flowgistics\ConverseMsBotframework\BotframeworkDriver;
use Flowgistics\ConverseMsBotframework\Tests\Fixtures\GreetingHandler;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Facades\Converse;

const PERSONAL_REPLY_URL = TEAMS_SERVICE_URL.'v3/conversations/a%3A1PersonalConversationId/activities';

beforeEach(function (): void {
    fakeBotframework(['login.botframework.com/*' => Http::response(signingKeys())]);

    Converse::bot('support', GreetingHandler::class)->connection('teams');
});

it('registers the botframework driver', function (): void {
    $driver = Converse::connection('teams');

    expect($driver)->toBeInstanceOf(BotframeworkDriver::class)
        ->and($driver->connection())->toBe('teams')
        ->and($driver->platform())->toBe('botframework');
});

it('supports the capabilities Microsoft Teams offers', function (): void {
    $supported = collect(Capability::cases())
        ->filter(fn (Capability $capability): bool => $capability->supportedBy(Converse::connection('teams')))
        ->map->value
        ->values()
        ->all();

    expect($supported)->toBe([
        'add-reaction',
        'delete-message',
        'download-attachment',
        'edit-message',
        'find-channel',
        'get-channel',
        'get-user',
        'open-direct-message',
        'remove-reaction',
        'send-attachment',
        'send-ephemeral-message',
        'update-status',
    ]);
});

it('answers personal chat messages', function (): void {
    $this->postJson('/converse/support/teams', activity('personal_message'), ['Authorization' => 'Bearer '.botframeworkJwt()])
        ->assertNoContent();

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === PERSONAL_REPLY_URL
        && $request['text'] === 'Hello, Ada Lovelace!');
});

it('answers mentions inside the channel reply chain', function (): void {
    $this->postJson('/converse/support/teams', activity('channel_mention'), ['Authorization' => 'Bearer '.botframeworkJwt()])
        ->assertNoContent();

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === TEAMS_SERVICE_URL.'v3/conversations/19%3Ageneral%40thread.tacv2%3Bmessageid%3D1764583200000/activities'
        && $request['text'] === 'Hello, Ada Lovelace!');
});

it('ignores channel messages that do not mention the bot', function (): void {
    $activity = activity('channel_mention', ['text' => 'Just chatting']);
    $activity['entities'] = [];

    $this->postJson('/converse/support/teams', $activity, ['Authorization' => 'Bearer '.botframeworkJwt()])
        ->assertNoContent();

    Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/activities'));
});

it('routes card submissions to the action handler', function (): void {
    $this->postJson('/converse/support/teams', activity('card_action'), ['Authorization' => 'Bearer '.botframeworkJwt()])
        ->assertNoContent();

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === PERSONAL_REPLY_URL
        && $request['text'] === 'You chose token-1.');
});

it('routes configured commands to the command handler', function (): void {
    config()->set('converse.connections.teams.commands', ['summarize']);
    app(ConverseManager::class)->forgetInstance('teams');

    $this->postJson('/converse/support/teams', activity('personal_message', ['text' => '/summarize this week']), ['Authorization' => 'Bearer '.botframeworkJwt()])
        ->assertNoContent();

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === PERSONAL_REPLY_URL
        && $request['text'] === 'Running summarize for [this week].');
});
