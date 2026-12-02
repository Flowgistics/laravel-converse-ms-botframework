<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\Channel;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\User;

beforeEach(function (): void {
    $this->driver = Converse::connection('teams');
});

const TEAM_URL = TEAMS_SERVICE_URL.'v3/teams/19%3Ateam%40thread.tacv2';

function teamChannels(): array
{
    return ['conversations' => [
        ['id' => '19:team@thread.tacv2', 'name' => null],
        ['id' => '19:general@thread.tacv2', 'name' => 'Releases'],
    ]];
}

it('looks up users the bot has heard from', function (): void {
    fakeBotframework([TEAMS_SERVICE_URL.'*' => Http::response([
        'id' => '29:1AdaLovelaceUserId',
        'name' => 'Ada Lovelace',
        'aadObjectId' => 'aaaaaaaa-0000-0000-0000-000000000001',
        'email' => 'ada@example.com',
        'userPrincipalName' => 'ada@contoso.com',
    ])]);

    iterator_to_array($this->driver->events(activity('channel_mention')));

    $user = $this->driver->getUser('29:1AdaLovelaceUserId');

    expect($user)->toBeInstanceOf(User::class)
        ->and($user->id())->toBe('29:1AdaLovelaceUserId')
        ->and($user->name())->toBe('Ada Lovelace')
        ->and($user->username())->toBe('ada@contoso.com')
        ->and($user->isSelf())->toBeFalse();

    Http::assertSent(fn (ClientRequest $request): bool => $request->method() === 'GET'
        && $request->url() === TEAMS_SERVICE_URL.'v3/conversations/19%3Ateam%40thread.tacv2/members/29%3A1AdaLovelaceUserId');
});

it('looks up users in the personal chat they wrote from', function (): void {
    fakeBotframework([TEAMS_SERVICE_URL.'*' => Http::response(['id' => '29:1AdaLovelaceUserId', 'name' => '', 'email' => 'ada@example.com'])]);

    iterator_to_array($this->driver->events(activity('personal_message')));

    $user = $this->driver->getUser('29:1AdaLovelaceUserId');

    expect($user?->name())->toBeNull()
        ->and($user?->username())->toBe('ada@example.com');

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === TEAMS_SERVICE_URL.'v3/conversations/a%3A1PersonalConversationId/members/29%3A1AdaLovelaceUserId');
});

it('returns no user it cannot look up', function (): void {
    fakeBotframework([TEAMS_SERVICE_URL.'*' => Http::response(['error' => ['code' => 'MemberNotFoundInConversation']], 404)]);

    expect($this->driver->getUser('29:1AdaLovelaceUserId'))->toBeNull();

    iterator_to_array($this->driver->events(activity('personal_message')));

    expect($this->driver->getUser('29:1AdaLovelaceUserId'))->toBeNull();
});

it('throws when a user lookup fails', function (): void {
    fakeBotframework([TEAMS_SERVICE_URL.'*' => Http::response(['error' => ['message' => 'Bot is not part of the conversation roster.']], 403)]);

    iterator_to_array($this->driver->events(activity('personal_message')));

    $this->driver->getUser('29:1AdaLovelaceUserId');
})->throws(DriverRequestException::class, 'Bot is not part of the conversation roster.');

it('looks up the names of channels in teams the bot has heard from', function (string $id, string $name): void {
    fakeBotframework([TEAM_URL.'/conversations' => Http::response(teamChannels())]);

    iterator_to_array($this->driver->events(activity('channel_mention', ['conversation' => ['id' => $id], 'channelData' => ['channel' => ['id' => $id]]])));

    $channel = $this->driver->getChannel($id);

    expect($channel)->toBeInstanceOf(Channel::class)
        ->and($channel->id())->toBe($id)
        ->and($channel->name())->toBe($name)
        ->and($channel->isDirectMessage())->toBeFalse();
})->with([
    'named channel' => ['19:general@thread.tacv2', 'Releases'],
    'general channel' => ['19:team@thread.tacv2', 'General'],
]);

it('returns channels it knows nothing about by their id', function (): void {
    Http::fake();

    $channel = $this->driver->getChannel('19:unknown@thread.v2');

    expect($channel->id())->toBe('19:unknown@thread.v2')
        ->and($channel->name())->toBeNull();

    Http::assertNothingSent();
});

it('returns no name for channels that were removed from their team', function (): void {
    fakeBotframework([TEAM_URL.'/conversations' => Http::response(['conversations' => []])]);

    iterator_to_array($this->driver->events(activity('channel_mention')));

    expect($this->driver->getChannel('19:general@thread.tacv2')->name())->toBeNull();
});

it('finds channels by name in teams the bot has heard from', function (string $name, ?string $id): void {
    fakeBotframework([
        TEAM_URL.'/conversations' => Http::response(teamChannels()),
        TEAM_URL => Http::response(['id' => '19:team@thread.tacv2', 'name' => 'Engineering']),
    ]);

    iterator_to_array($this->driver->events(activity('channel_mention')));

    expect($this->driver->findChannel($name)?->id())->toBe($id);
})->with([
    'channel name' => ['releases', '19:general@thread.tacv2'],
    'hash prefix' => ['#Releases', '19:general@thread.tacv2'],
    'general channel' => ['General', '19:team@thread.tacv2'],
    'team and channel' => ['Engineering/Releases', '19:general@thread.tacv2'],
    'other team' => ['Marketing/Releases', null],
    'unknown channel' => ['Random', null],
]);

it('finds no channels before the bot has heard from a team', function (): void {
    Http::fake();

    expect($this->driver->findChannel('General'))->toBeNull();

    Http::assertNothingSent();
});
