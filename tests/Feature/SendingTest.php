<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Enums\ThreadStatus;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Exceptions\InvalidCardException;
use Laravel\Converse\Exceptions\RateLimitedException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

beforeEach(function (): void {
    $this->driver = Converse::connection('teams');
    $this->personal = new Thread('teams', 'a:1PersonalConversationId', directMessage: true);
    $this->channel = new Thread('teams', '19:general@thread.tacv2', '1764583200000');
});

const PERSONAL_ACTIVITIES = 'https://smba.trafficmanager.net/teams/v3/conversations/a%3A1PersonalConversationId/activities';

const CHANNEL_ACTIVITIES = 'https://smba.trafficmanager.net/teams/v3/conversations/19%3Ageneral%40thread.tacv2%3Bmessageid%3D1764583200000/activities';

it('sends plain strings as plain text', function (): void {
    fakeBotframework();

    $sent = $this->driver->sendMessage($this->personal, 'Hello *there*.');

    expect($sent->id())->toBe('1764583230000')
        ->and($sent->thread())->toBe($this->personal);

    Http::assertSent(fn (ClientRequest $request): bool => $request->method() === 'POST'
        && $request->url() === PERSONAL_ACTIVITIES
        && $request->hasHeader('Authorization', 'Bearer bot-token')
        && $request->data() === ['type' => 'message', 'text' => 'Hello *there*.', 'textFormat' => 'plain']);
});

it('sends markdown as markdown', function (): void {
    fakeBotframework();

    $this->driver->sendMessage($this->personal, Markdown::make('**Bold** and _italic_'));

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === PERSONAL_ACTIVITIES
        && $request['text'] === '**Bold** and _italic_'
        && $request['textFormat'] === 'markdown');
});

it('replies inside channel reply chains', function (): void {
    fakeBotframework();

    $this->driver->sendMessage($this->channel, 'Threaded');

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === CHANNEL_ACTIVITIES);
});

it('posts to the channel itself without a thread', function (): void {
    fakeBotframework();

    $this->driver->sendMessage($this->channel->forChannel(), 'New post');

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://smba.trafficmanager.net/teams/v3/conversations/19%3Ageneral%40thread.tacv2/activities');
});

it('uses the configured service url for unknown conversations', function (): void {
    config()->set('converse.connections.teams.service_url', 'https://smba.trafficmanager.net/emea/');
    app(ConverseManager::class)->forgetInstance('teams');

    fakeBotframework();

    Converse::connection('teams')->sendMessage($this->personal, 'Hello');

    Http::assertSent(fn (ClientRequest $request): bool => str_starts_with($request->url(), 'https://smba.trafficmanager.net/emea/v3/conversations/'));
});

it('turns mentions into Teams mention entities', function (): void {
    fakeBotframework();

    $mention = $this->driver->mention(new User('29:1GraceHopperUserId', 'Grace Hopper'));

    expect($mention->content())->toBe('<at id="29:1GraceHopperUserId">Grace Hopper</at>');

    $this->driver->sendMessage($this->personal, "Ping {$mention}, please review.");

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === PERSONAL_ACTIVITIES
        && $request['text'] === 'Ping <at>Grace Hopper</at>, please review.'
        && $request['textFormat'] === 'markdown'
        && $request['entities'] === [[
            'type' => 'mention',
            'text' => '<at>Grace Hopper</at>',
            'mentioned' => ['id' => '29:1GraceHopperUserId', 'name' => 'Grace Hopper'],
        ]]);
});

it('mentions users by id when their name is unknown', function (): void {
    expect($this->driver->mention('29:1GraceHopperUserId')->content())->toBe('<at id="29:1GraceHopperUserId">29:1GraceHopperUserId</at>');
});

it('sends cards as adaptive cards', function (): void {
    fakeBotframework();

    $card = Card::make('Deploy finished')->withChildren(
        Text::make('All checks passed.'),
        Actions::make(Button::make('rollback')->withLabel('Roll back')->danger()),
    );

    $this->driver->sendMessage($this->personal, $card);

    Http::assertSent(function (ClientRequest $request): bool {
        if ($request->url() !== PERSONAL_ACTIVITIES) {
            return false;
        }

        $attachment = $request['attachments'][0];

        return $request['type'] === 'message'
            && $request['summary'] === 'Deploy finished'
            && ! isset($request['text'])
            && $attachment['contentType'] === 'application/vnd.microsoft.card.adaptive'
            && $attachment['content']['type'] === 'AdaptiveCard'
            && $attachment['content']['body'][0]['text'] === 'Deploy finished'
            && $attachment['content']['body'][2]['actions'][0]['data'] === ['converse_action' => 'rollback'];
    });
});

it('sends raw adaptive cards untouched', function (): void {
    fakeBotframework();

    $raw = ['type' => 'AdaptiveCard', 'version' => '1.6', 'body' => [['type' => 'TextBlock', 'text' => 'Raw']]];

    $this->driver->sendMessage($this->personal, Card::make('Fallback')->withRaw('botframework', $raw));

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === PERSONAL_ACTIVITIES
        && $request['attachments'][0]['content'] === $raw
        && $request['summary'] === 'Fallback');
});

it('edits messages', function (): void {
    fakeBotframework();

    $sent = $this->driver->editMessage($this->personal, '1764583230000', 'Updated');

    expect($sent->id())->toBe('1764583230000');

    Http::assertSent(fn (ClientRequest $request): bool => $request->method() === 'PUT'
        && $request->url() === PERSONAL_ACTIVITIES.'/1764583230000'
        && $request->data() === ['type' => 'message', 'text' => 'Updated', 'textFormat' => 'plain', 'id' => '1764583230000']);
});

it('deletes messages', function (): void {
    fakeBotframework();

    $this->driver->deleteMessage($this->channel, '1764583230000');

    Http::assertSent(fn (ClientRequest $request): bool => $request->method() === 'DELETE'
        && $request->url() === CHANNEL_ACTIVITIES.'/1764583230000');
});

it('sends typing indicators', function (): void {
    fakeBotframework();

    $this->driver->updateStatus($this->personal, ThreadStatus::Thinking);
    $this->driver->updateStatus($this->personal, ThreadStatus::Idle);

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === PERSONAL_ACTIVITIES && $request->data() === ['type' => 'typing']);
    Http::assertSentCount(2);
});

it('adds and removes reactions', function (Emoji|string $emoji, string $type): void {
    fakeBotframework();

    $this->driver->addReaction($this->personal, '1764583230000', $emoji);
    $this->driver->removeReaction($this->personal, '1764583230000', $emoji);

    Http::assertSent(fn (ClientRequest $request): bool => $request->method() === 'PUT'
        && $request->url() === PERSONAL_ACTIVITIES."/1764583230000/reactions/{$type}");
    Http::assertSent(fn (ClientRequest $request): bool => $request->method() === 'DELETE'
        && $request->url() === PERSONAL_ACTIVITIES."/1764583230000/reactions/{$type}");
})->with([
    'emoji case' => [Emoji::ThumbsUp, 'like'],
    'emoji case with a unicode reaction type' => [Emoji::Party, '1f389_partypopper'],
    'shortcode' => ['eyes', '1f440_eyes'],
    'unicode' => ['❤️', 'heart'],
    'native reaction type' => ['1f525_fire', '1f525_fire'],
]);

it('maps every converse emoji to a teams reaction type', function (): void {
    fakeBotframework();

    foreach (Emoji::cases() as $emoji) {
        $this->driver->addReaction($this->personal, '1764583230000', $emoji);
    }

    $types = Http::recorded()
        ->map(fn (array $pair): string => $pair[0]->url())
        ->filter(fn (string $url): bool => str_contains($url, '/reactions/'))
        ->map(fn (string $url): string => Str::afterLast($url, '/'))
        ->values()
        ->all();

    expect($types)->toHaveCount(count(Emoji::cases()))
        ->and($types)->not->toContain('thumbsdown', 'tada', 'wave', 'hundred', 'ok_hand', 'date', 'sunny');
});

it('sends ephemeral messages as targeted messages in channels', function (): void {
    fakeBotframework();

    $sent = $this->driver->sendEphemeralMessage($this->channel, 'Only you can see this.', new User('29:1AdaLovelaceUserId', 'Ada Lovelace'));

    expect($sent->id())->toBe('1764583230000');

    Http::assertSent(fn (ClientRequest $request): bool => $request->method() === 'POST'
        && $request->url() === CHANNEL_ACTIVITIES.'?isTargetedActivity=true'
        && $request['text'] === 'Only you can see this.'
        && $request['recipient'] === ['id' => '29:1AdaLovelaceUserId', 'name' => 'Ada Lovelace']);
});

it('sends ephemeral messages in personal chats as regular messages', function (): void {
    fakeBotframework();

    $this->driver->sendEphemeralMessage($this->personal, 'Only you can see this.', new User('29:1AdaLovelaceUserId'));

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === PERSONAL_ACTIVITIES
        && ! isset($request['recipient']));
});

it('opens direct messages in the configured tenant', function (): void {
    fakeBotframework(['smba.trafficmanager.net/teams/v3/conversations' => Http::response(['id' => 'a:1NewConversationId'])]);

    $thread = $this->driver->openDirectMessage('29:1GraceHopperUserId');

    expect($thread->channel()->id())->toBe('a:1NewConversationId')
        ->and($thread->id())->toBeNull()
        ->and($thread->isDirectMessage())->toBeTrue();

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://smba.trafficmanager.net/teams/v3/conversations'
        && $request->data() === [
            'bot' => ['id' => '28:'.TEAMS_APP_ID],
            'members' => [['id' => '29:1GraceHopperUserId']],
            'isGroup' => false,
            'tenantId' => TEAMS_TENANT_ID,
            'channelData' => ['tenant' => ['id' => TEAMS_TENANT_ID]],
        ]);
});

it('opens direct messages through the service url and tenant a user last wrote from', function (): void {
    config()->set('converse.connections.teams.tenant_id', null);
    app(ConverseManager::class)->forgetInstance('teams');

    fakeBotframework([
        'smba.trafficmanager.net/emea/*/v3/conversations' => Http::response(['id' => 'a:1NewConversationId']),
    ]);

    $driver = Converse::connection('teams');

    iterator_to_array($driver->events(activity('personal_message')));

    $thread = $driver->openDirectMessage('29:1AdaLovelaceUserId');
    $driver->sendMessage($thread, 'Hi again');

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === TEAMS_SERVICE_URL.'v3/conversations'
        && $request['tenantId'] === TEAMS_TENANT_ID);
    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === TEAMS_SERVICE_URL.'v3/conversations/a%3A1NewConversationId/activities');
    Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), 'login.microsoftonline.com/botframework.com/'));
});

it('cannot open direct messages without knowing the tenant', function (): void {
    config()->set('converse.connections.teams.tenant_id', null);
    app(ConverseManager::class)->forgetInstance('teams');

    Http::fake();

    expect(fn () => Converse::connection('teams')->openDirectMessage('29:1GraceHopperUserId'))
        ->toThrow(DriverException::class, 'requires the [tenant_id] connection option');

    Http::assertNothingSent();
});

it('links to a chat with the bot for account linking', function (): void {
    expect($this->driver->deepLink('ABC-123'))
        ->toBe('https://teams.microsoft.com/l/chat/0/0?users=28%3A'.TEAMS_APP_ID.'&message=ABC-123');
});

it('authenticates with the client credentials of the bot', function (): void {
    fakeBotframework();

    $this->driver->sendMessage($this->personal, 'One');
    $this->driver->sendMessage($this->personal, 'Two');

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://login.microsoftonline.com/'.TEAMS_TENANT_ID.'/oauth2/v2.0/token'
        && $request->data() === [
            'grant_type' => 'client_credentials',
            'client_id' => TEAMS_APP_ID,
            'client_secret' => 'client-secret',
            'scope' => 'https://api.botframework.com/.default',
        ]);
    Http::assertSentCount(3);
});

it('renews a rejected access token once', function (): void {
    Http::fake([
        'login.microsoftonline.com/*' => Http::sequence()
            ->push(['access_token' => 'stale-token', 'expires_in' => 3599])
            ->push(['access_token' => 'fresh-token', 'expires_in' => 3599]),
        'smba.trafficmanager.net/*' => Http::sequence()
            ->push(['message' => 'Authorization has been denied for this request.'], 401)
            ->push(['id' => '1764583230000']),
    ]);

    expect($this->driver->sendMessage($this->personal, 'Hello')->id())->toBe('1764583230000');

    Http::assertSent(fn (ClientRequest $request): bool => $request->hasHeader('Authorization', 'Bearer fresh-token'));
});

it('reports rejected credentials', function (): void {
    Http::fake(['login.microsoftonline.com/*' => Http::response(['error' => 'invalid_client'], 401)]);

    expect(fn () => $this->driver->sendMessage($this->personal, 'Hello'))
        ->toThrow(DriverRequestException::class, 'Microsoft rejected the Bot Framework credentials with status [401] and error [invalid_client].');
});

it('requires credentials', function (): void {
    config()->set('converse.connections.teams.app_password', null);
    app(ConverseManager::class)->forgetInstance('teams');

    Http::fake();

    expect(fn () => Converse::connection('teams')->sendMessage($this->personal, 'Hello'))
        ->toThrow(DriverException::class, 'requires the [app_id] and [app_password] options');
});

it('reports failed api calls', function (): void {
    fakeBotframework(['smba.trafficmanager.net/*' => Http::response(['error' => ['code' => 'BadArgument', 'message' => 'Unknown conversation']], 400)]);

    expect(fn () => $this->driver->sendMessage($this->personal, 'Hello'))
        ->toThrow(DriverRequestException::class, 'Bot Framework API call [POST v3/conversations/a%3A1PersonalConversationId/activities] failed with status [400] and error [Unknown conversation].');
});

it('reports messages that are too large', function (): void {
    fakeBotframework(['smba.trafficmanager.net/*' => Http::response(['error' => ['code' => 'MessageSizeTooBig']], 413)]);

    expect(fn () => $this->driver->sendMessage($this->personal, str_repeat('a', 200000)))
        ->toThrow(InvalidCardException::class);
});

it('reports rate limits', function (): void {
    fakeBotframework(['smba.trafficmanager.net/*' => Http::response(['error' => ['message' => 'Too many requests']], 429, ['Retry-After' => '30'])]);

    try {
        $this->driver->sendMessage($this->personal, 'Hello');
    } catch (RateLimitedException $exception) {
        expect($exception->retryAfter())->toBe(30);

        return;
    }

    $this->fail('The rate limit was not reported.');
});

it('waits out short rate limits', function (): void {
    fakeBotframework(['smba.trafficmanager.net/*' => Http::sequence()
        ->push(['error' => ['message' => 'Too many requests']], 429, ['Retry-After' => '0'])
        ->push(['id' => '1764583230000'])]);

    expect($this->driver->sendMessage($this->personal, 'Hello')->id())->toBe('1764583230000');
});

it('reports direct messages Teams did not open', function (): void {
    fakeBotframework(['smba.trafficmanager.net/teams/v3/conversations' => Http::response([])]);

    expect(fn () => $this->driver->openDirectMessage('29:1GraceHopperUserId'))
        ->toThrow(DriverException::class, 'Unable to open a Microsoft Teams direct message.');
});

it('reports when Microsoft cannot be reached', function (): void {
    Http::fake(['login.microsoftonline.com/*' => fn () => throw new ConnectionException('Connection timed out')]);

    expect(fn () => $this->driver->sendMessage($this->personal, 'Hello'))
        ->toThrow(DriverException::class, 'Unable to reach Microsoft to authenticate the Bot Framework connection.');
});

it('reports when Microsoft issues no access token', function (): void {
    Http::fake(['login.microsoftonline.com/*' => Http::response(['token_type' => 'Bearer'])]);

    expect(fn () => $this->driver->sendMessage($this->personal, 'Hello'))
        ->toThrow(DriverException::class, 'Microsoft did not issue a Bot Framework access token.');
});
