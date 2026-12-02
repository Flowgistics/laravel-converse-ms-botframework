<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;

beforeEach(function (): void {
    $this->driver = Converse::connection('teams');
});

function teamsEvents(array $activity): array
{
    return iterator_to_array(Converse::connection('teams')->events($activity), false);
}

it('normalizes personal chat messages as direct messages', function (): void {
    [$message] = teamsEvents(activity('personal_message'));

    expect($message)->toBeInstanceOf(Message::class)
        ->and($message->text())->toBe('Hello there')
        ->and($message->id())->toBe('1764583200000')
        ->and($message->eventId())->toBe('1764583200000')
        ->and($message->isDirectMessage())->toBeTrue()
        ->and($message->isMention())->toBeFalse()
        ->and($message->sentAt()->format('Y-m-d H:i:s.v'))->toBe('2026-12-01 10:00:00.123')
        ->and($message->user()->id())->toBe('29:1AdaLovelaceUserId')
        ->and($message->user()->name())->toBe('Ada Lovelace')
        ->and($message->user()->isBot())->toBeFalse()
        ->and($message->user()->isSelf())->toBeFalse()
        ->and($message->thread()->connection())->toBe('teams')
        ->and($message->thread()->channel()->id())->toBe('a:1PersonalConversationId')
        ->and($message->thread()->id())->toBeNull()
        ->and($message->thread()->isDirectMessage())->toBeTrue()
        ->and($message->hasAttachments())->toBeFalse();
});

it('detects mentions of the bot and strips them from the text', function (): void {
    [$message] = teamsEvents(activity('channel_mention'));

    expect($message->isMention())->toBeTrue()
        ->and($message->isDirectMessage())->toBeFalse()
        ->and($message->text())->toBe('what is the status of @Grace Hopper?');
});

it('maps channel reply chains onto threads', function (): void {
    [$message] = teamsEvents(activity('channel_mention'));

    expect($message->thread()->channel()->id())->toBe('19:general@thread.tacv2')
        ->and($message->thread()->id())->toBe('1764583200000');
});

it('starts a thread for a channel post without a reply chain', function (): void {
    [$message] = teamsEvents(activity('channel_mention', ['id' => '1764583999999', 'conversation' => ['id' => '19:general@thread.tacv2']]));

    expect($message->thread()->channel()->id())->toBe('19:general@thread.tacv2')
        ->and($message->thread()->id())->toBe('1764583999999');
});

it('keeps group chats flat', function (): void {
    [$message] = teamsEvents(activity('group_chat'));

    expect($message->thread()->channel()->id())->toBe('19:meeting-room@thread.v2')
        ->and($message->thread()->id())->toBeNull()
        ->and($message->isDirectMessage())->toBeFalse()
        ->and($message->isMention())->toBeFalse();
});

it('infers the conversation type from older payloads', function (): void {
    $personal = activity('personal_message');
    unset($personal['conversation']['conversationType']);
    $personal['conversation']['isGroup'] = false;

    $channel = activity('channel_mention', ['conversation' => ['id' => '19:general@thread.tacv2']]);
    unset($channel['conversation']['conversationType']);

    expect(teamsEvents($personal)[0]->isDirectMessage())->toBeTrue()
        ->and(teamsEvents($channel)[0]->thread()->id())->toBe('1764583200000');
});

it('recognizes messages sent by the bot itself', function (): void {
    [$message] = teamsEvents(activity('personal_message', ['from' => ['id' => '28:'.strtoupper(TEAMS_APP_ID), 'name' => 'Converse Bot', 'role' => 'bot']]));

    expect($message->user()->isSelf())->toBeTrue()
        ->and($message->user()->isBot())->toBeTrue();
});

it('normalizes card submissions as actions', function (): void {
    [$action] = teamsEvents(activity('card_action'));

    expect($action)->toBeInstanceOf(Action::class)
        ->and($action->actionId())->toBe('approve')
        ->and($action->value())->toBe('token-1')
        ->and($action->messageId())->toBe('1764583230000')
        ->and($action->eventId())->toBe('1764583260000')
        ->and($action->isDirectMessage())->toBeTrue()
        ->and($action->user()->id())->toBe('29:1AdaLovelaceUserId')
        ->and($action->thread()->channel()->id())->toBe('a:1PersonalConversationId');
});

it('reads the selected option of a submitted select', function (): void {
    [$action] = teamsEvents([...activity('card_action'), 'value' => [
        'converse_action' => 'priority',
        'converse_input' => 'converse_input_priority',
        'converse_input_priority' => 'high',
    ]]);

    expect($action->actionId())->toBe('priority')
        ->and($action->value())->toBe('high');
});

it('passes custom card submissions through as json', function (): void {
    [$action] = teamsEvents([...activity('card_action'), 'value' => ['verb' => 'refresh', 'count' => 2]]);

    expect($action->actionId())->toBe('botframework_submit')
        ->and($action->value())->toBe('{"verb":"refresh","count":2}');
});

it('treats a message with text and a value as a message', function (): void {
    [$message] = teamsEvents(activity('card_action', ['text' => 'Approve']));

    expect($message)->toBeInstanceOf(Message::class)
        ->and($message->text())->toBe('Approve');
});

it('normalizes edited messages', function (): void {
    [$event] = teamsEvents(activity('message_update'));

    expect($event)->toBeInstanceOf(MessageUpdated::class)
        ->and($event->message()->text())->toBe('Hello again')
        ->and($event->message()->id())->toBe('1764583200000')
        ->and($event->message()->isEdited())->toBeTrue()
        ->and($event->message()->editedAt()->format(DATE_ATOM))->toBe('2026-12-01T10:05:00+00:00')
        ->and($event->eventId())->toStartWith('1764583200000:updated:');
});

it('normalizes deleted messages', function (): void {
    [$event] = teamsEvents(activity('message_delete'));

    expect($event)->toBeInstanceOf(MessageDeleted::class)
        ->and($event->messageId())->toBe('1764583200000')
        ->and($event->eventId())->toBe('1764583200000:deleted')
        ->and($event->thread()->channel()->id())->toBe('19:general@thread.tacv2')
        ->and($event->thread()->id())->toBe('1764583100000')
        ->and($event->deletedAt()?->format(DATE_ATOM))->toBe('2026-12-01T10:06:00+00:00');
});

it('normalizes added and removed reactions', function (): void {
    $events = teamsEvents(activity('reaction'));

    expect($events)->toHaveCount(3)
        ->and($events)->each->toBeInstanceOf(Reaction::class)
        ->and(array_map(fn (Reaction $reaction): array => [$reaction->emoji(), $reaction->isAdded(), $reaction->messageId(), $reaction->eventId()], $events))->toBe([
            ['👍', true, '1764583230000', 'f:reaction-activity:added:like'],
            ['1f525_fire', true, '1764583230000', 'f:reaction-activity:added:1f525_fire'],
            ['❤', false, '1764583230000', 'f:reaction-activity:removed:heart'],
        ]);
});

it('normalizes file and image attachments', function (): void {
    [$message] = teamsEvents(activity('file_message'));

    [$file, $image] = $message->attachments()->all();

    expect($message->attachments())->toHaveCount(2)
        ->and($file->type())->toBe(AttachmentType::Document)
        ->and($file->mimeType())->toBe('application/pdf')
        ->and($file->name())->toBe('report.pdf')
        ->and($file->id())->toBe('5d2a3b1e-0000-0000-0000-000000000001')
        ->and($file->url())->toBe('https://contoso-my.sharepoint.com/personal/ada/_layouts/15/download.aspx?UniqueId=file-1&tempauth=secret')
        ->and($image->type())->toBe(AttachmentType::Image)
        ->and($image->mimeType())->toBe('image/png')
        ->and($image->url())->toBe(TEAMS_SERVICE_URL.'v3/attachments/0-weu-d1-pasted/views/original');
});

it('normalizes alternative teams reaction types to their emoji', function (): void {
    $events = teamsEvents([...activity('reaction'), 'reactionsAdded' => [['type' => 'cwl'], ['type' => 'fire'], ['type' => '1f525_fire']], 'reactionsRemoved' => []]);

    expect(array_map(fn (Reaction $reaction): string => $reaction->emoji(), $events))->toBe(['😂', '🔥', '1f525_fire']);
});

it('ignores activities it does not understand', function (array $activity): void {
    expect(teamsEvents($activity))->toBe([]);
})->with([
    'conversation update' => [fn (): array => activity('personal_message', ['type' => 'conversationUpdate'])],
    'installation update' => [fn (): array => activity('personal_message', ['type' => 'installationUpdate'])],
    'invoke' => [fn (): array => activity('personal_message', ['type' => 'invoke'])],
    'missing conversation' => [fn (): array => ['type' => 'message', 'text' => 'Hello']],
]);

it('remembers the service url of each conversation for proactive messages', function (): void {
    Http::fake(['login.microsoftonline.com/*' => Http::response(['access_token' => 'bot-token', 'expires_in' => 3599]), '*' => Http::response(['id' => '1'])]);

    teamsEvents(activity('channel_mention', ['serviceUrl' => 'https://smba.trafficmanager.net/amer/']));

    $this->driver->sendMessage(new Thread('teams', '19:general@thread.tacv2'), 'Hello');

    Http::assertSent(fn ($request): bool => $request->url() === 'https://smba.trafficmanager.net/amer/v3/conversations/19%3Ageneral%40thread.tacv2/activities');
});

it('skips reactions and attachments it cannot use', function (): void {
    $events = teamsEvents([...activity('reaction'), 'reactionsAdded' => [['type' => '']], 'reactionsRemoved' => []]);

    [$message] = teamsEvents([...activity('file_message'), 'attachments' => [
        ['contentType' => 'application/vnd.microsoft.teams.file.download.info', 'name' => 'report.pdf', 'content' => ['fileType' => 'pdf']],
        ['contentType' => 'image/png', 'name' => 'chart.png'],
        ['contentType' => 'application/vnd.microsoft.card.adaptive', 'content' => []],
        'not-an-attachment',
    ]]);

    expect($events)->toBe([])
        ->and($message->attachments())->toBeEmpty();
});

it('only remembers secure service urls', function (): void {
    Http::fake(['login.microsoftonline.com/*' => Http::response(['access_token' => 'bot-token', 'expires_in' => 3599]), '*' => Http::response(['id' => '1'])]);

    teamsEvents(activity('personal_message', ['serviceUrl' => 'http://localhost:3978/']));

    $this->driver->sendMessage(new Thread('teams', 'a:1PersonalConversationId'), 'Hello');

    Http::assertSent(fn ($request): bool => str_starts_with($request->url(), 'https://smba.trafficmanager.net/teams/v3/conversations/'));
});

it('normalizes configured commands', function (string $text, string $arguments): void {
    config()->set('converse.connections.teams.commands', ['Summarize', '/deploy']);
    app(ConverseManager::class)->forgetInstance('teams');

    [$command] = teamsEvents(activity('personal_message', ['text' => $text]));

    expect($command)->toBeInstanceOf(Command::class)
        ->and($command->name())->toBe(str_contains(strtolower($text), 'deploy') ? 'deploy' : 'summarize')
        ->and($command->text())->toBe($arguments)
        ->and($command->user()->id())->toBe('29:1AdaLovelaceUserId')
        ->and($command->eventId())->toBe('1764583200000')
        ->and($command->isDirectMessage())->toBeTrue()
        ->and($command->thread()->channel()->id())->toBe('a:1PersonalConversationId');
})->with([
    'bare name' => ['summarize', ''],
    'slash and arguments' => ['/summarize the last week ', 'the last week'],
    'other case' => ['Deploy production', 'production'],
]);

it('normalizes commands that mention the bot in channels', function (): void {
    config()->set('converse.connections.teams.commands', ['status']);
    app(ConverseManager::class)->forgetInstance('teams');

    [$command] = teamsEvents(activity('channel_mention', ['text' => '<at>Converse Bot</at> status api']));

    expect($command)->toBeInstanceOf(Command::class)
        ->and($command->name())->toBe('status')
        ->and($command->text())->toBe('api')
        ->and($command->isDirectMessage())->toBeFalse()
        ->and($command->thread()->id())->toBe('1764583200000');
});

it('treats other text as messages', function (?array $commands, string $text): void {
    config()->set('converse.connections.teams.commands', $commands);
    app(ConverseManager::class)->forgetInstance('teams');

    [$message] = teamsEvents(activity('personal_message', ['text' => $text]));

    expect($message)->toBeInstanceOf(Message::class)
        ->and($message->text())->toBe($text);
})->with([
    'unknown command' => [['status'], '/deploy now'],
    'command later in the text' => [['status'], 'what is the status'],
    'no commands configured' => [null, 'status'],
]);
