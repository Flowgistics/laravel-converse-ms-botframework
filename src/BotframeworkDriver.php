<?php

declare(strict_types=1);

namespace Flowgistics\ConverseMsBotframework;

use Carbon\CarbonImmutable;
use Flowgistics\ConverseMsBotframework\Concerns\ConfiguresBotframeworkApp;
use Flowgistics\ConverseMsBotframework\Concerns\ResolvesUsersAndChannels;
use Flowgistics\ConverseMsBotframework\Concerns\VerifiesBotframeworkRequests;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Converse\Attachment;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\LinkButton;
use Laravel\Converse\Concerns\BuildsCacheKeys;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Contracts\Drivers\ProvidesDeepLinks;
use Laravel\Converse\Contracts\Drivers\ProvidesSetup;
use Laravel\Converse\Contracts\Drivers\ReceivesWebhooks;
use Laravel\Converse\Contracts\Drivers\SupportsAddReactions;
use Laravel\Converse\Contracts\Drivers\SupportsDeleteMessages;
use Laravel\Converse\Contracts\Drivers\SupportsDownloadAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsEditMessages;
use Laravel\Converse\Contracts\Drivers\SupportsFindChannels;
use Laravel\Converse\Contracts\Drivers\SupportsGetChannels;
use Laravel\Converse\Contracts\Drivers\SupportsGetUsers;
use Laravel\Converse\Contracts\Drivers\SupportsOpenDirectMessages;
use Laravel\Converse\Contracts\Drivers\SupportsRemoveReactions;
use Laravel\Converse\Contracts\Drivers\SupportsSendAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsSendEphemeralMessages;
use Laravel\Converse\Contracts\Drivers\SupportsUpdateStatuses;
use Laravel\Converse\Contracts\Drivers\TreatsDirectMessagesAsMentions;
use Laravel\Converse\Drivers\Concerns\RetriesRateLimits;
use Laravel\Converse\Drivers\Driver;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Enums\ThreadStatus;
use Laravel\Converse\Exceptions\AttachmentException;
use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\Exceptions\InvalidCardException;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\User;
use Symfony\Component\Mime\MimeTypes;

class BotframeworkDriver extends Driver implements ProvidesDeepLinks, ProvidesSetup, ReceivesWebhooks, SupportsAddReactions, SupportsDeleteMessages, SupportsDownloadAttachments, SupportsEditMessages, SupportsFindChannels, SupportsGetChannels, SupportsGetUsers, SupportsOpenDirectMessages, SupportsRemoveReactions, SupportsSendAttachments, SupportsSendEphemeralMessages, SupportsUpdateStatuses, TreatsDirectMessagesAsMentions
{
    use BuildsCacheKeys;
    use ConfiguresBotframeworkApp;
    use ResolvesUsersAndChannels;
    use RetriesRateLimits;
    use VerifiesBotframeworkRequests;

    public const string PLATFORM = 'botframework';

    /** @see https://learn.microsoft.com/en-us/microsoftteams/platform/bots/how-to/conversations/send-proactive-messages */
    protected const string SERVICE_URL = 'https://smba.trafficmanager.net/teams/';

    protected const string LOGIN_URL = 'https://login.microsoftonline.com';

    protected const string SCOPE = 'https://api.botframework.com/.default';

    protected const string MULTI_TENANT = 'botframework.com';

    protected const string BOT_PREFIX = '28:';

    protected const string MESSAGE_ID = ';messageid=';

    protected const string FILE_DOWNLOAD_INFO = 'application/vnd.microsoft.teams.file.download.info';

    protected const int CONVERSATION_TTL = 2592000;

    /** @see https://learn.microsoft.com/en-us/microsoftteams/platform/bots/how-to/conversations/conversation-messages#send-images-to-users */
    protected const int MAX_INLINE_IMAGE_BYTES = 1048576;

    /** @var array<int, string> */
    protected const array FILE_HOSTS = ['*.sharepoint.com', '*.sharepoint.us', '*.sharepoint-mil.us', '*.sharepoint.cn'];

    /** @var array<int, string> */
    protected const array CONNECTOR_HOSTS = ['smba.trafficmanager.net', '*.trafficmanager.net', '*.botframework.com', '*.asm.skype.com'];

    /**
     * The Teams reaction types that match a Converse emoji.
     *
     * @see https://learn.microsoft.com/en-us/microsoftteams/platform/agents-in-teams/teams-reactions-reference
     *
     * @var array<string, string>
     */
    protected const array REACTIONS = [
        '👍' => 'like',
        '👎' => 'no',
        '❤' => 'heart',
        '😊' => 'blush',
        '😂' => 'laugh',
        '😮' => 'surprised',
        '😢' => 'sad',
        '😠' => 'angry',
        '🤔' => 'think',
        '👀' => '1f440_eyes',
        '🔥' => 'fire',
        '✅' => '2705_whiteheavycheckmark',
        '❌' => '274c_crossmark',
        '❓' => '2753_blackquestionmarkornament',
        '🎉' => '1f389_partypopper',
        '🚀' => 'launch',
        '⭐' => 'star',
        '👋' => '1f44b_wavinghand',
        '👏' => 'clap',
        '💯' => '1f4af_hundredpointssymbol',
        '⚠' => '26a0_warningsign',
        '🙌' => 'handsinair',
        '💪' => 'muscle',
        '👌' => 'ok',
        '📝' => '1f4dd_memo',
        '⚙' => '2699_gear',
        '🔧' => '1f527_wrench',
        '🐛' => 'bug',
        '📅' => '1f4c5_calendar',
        '🕐' => '1f550_oneoclock',
        '☀' => '2600_sunwithrays',
        '🌈' => 'rainbow',
    ];

    /**
     * Other Teams reaction types that users may react with for the same emoji.
     *
     * @var array<string, string>
     */
    protected const array REACTION_ALIASES = [
        'yes' => '👍',
        'smileeyes' => '😊',
        'cwl' => '😂',
        'cry' => '😢',
        'hi' => '👋',
        'clappinghands' => '👏',
    ];

    /**
     * @param  array<string, mixed>  $payload
     * @return iterable<int, BotEvent>
     */
    public function events(array $payload): iterable
    {
        if (($payload['conversation']['id'] ?? '') === '') {
            return;
        }

        $this->rememberConversation($payload);

        yield from match ($payload['type'] ?? null) {
            'message' => $this->messageEvents($payload),
            'messageUpdate' => [$this->messageUpdatedEvent($payload)],
            'messageDelete' => [$this->messageDeletedEvent($payload)],
            'messageReaction' => $this->reactionEvents($payload),
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $activity
     * @return iterable<int, Message|Action|Command>
     */
    protected function messageEvents(array $activity): iterable
    {
        if (is_array($activity['value'] ?? null) && trim((string) ($activity['text'] ?? '')) === '') {
            yield $this->actionEvent($activity, $activity['value']);

            return;
        }

        $thread = $this->thread($activity, startsThread: true);
        $text = $this->text($activity);
        $command = Str::lower(Str::ltrim(Str::before($text, ' '), '/'));

        if ($command !== '' && in_array($command, $this->commands(), true)) {
            yield new Command(
                thread: $thread,
                name: $command,
                user: $this->user((array) ($activity['from'] ?? [])),
                text: Str::contains($text, ' ') ? Str::trim(Str::after($text, ' ')) : '',
                eventId: $this->activityId($activity),
                raw: $activity,
                isDirectMessage: $this->isDirectMessage($activity),
            );

            return;
        }

        yield $this->message($activity, $thread)->withEventId($this->activityId($activity));
    }

    /**
     * The command names, without a slash, that the app declares in its Teams app manifest.
     *
     * @return array<int, string>
     */
    protected function commands(): array
    {
        return array_map(
            fn (mixed $command): string => Str::lower(Str::ltrim((string) $command, '/')),
            array_values((array) ($this->config['commands'] ?? [])),
        );
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    protected function messageUpdatedEvent(array $activity): MessageUpdated
    {
        $message = $this->message($activity, $this->thread($activity));

        return new MessageUpdated(
            $message->withEditedAt($message->sentAt())
                ->withEventId($this->activityId($activity).':updated:'.$message->sentAt()->format('Uu')),
        );
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    protected function messageDeletedEvent(array $activity): MessageDeleted
    {
        $messageId = $this->activityId($activity) ?? '';

        return new MessageDeleted(
            thread: $this->thread($activity),
            messageId: $messageId,
            user: $this->user((array) ($activity['from'] ?? [])),
            deletedAt: $this->timestamp($activity),
            eventId: $messageId.':deleted',
            raw: $activity,
            isDirectMessage: $this->isDirectMessage($activity),
        );
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    protected function message(array $activity, Thread $thread): Message
    {
        return Message::make(
            thread: $thread,
            text: $this->text($activity),
            user: $this->user((array) ($activity['from'] ?? [])),
            sentAt: $this->timestamp($activity),
        )->withMention($this->isMention($activity))
            ->withDirectMessage($this->isDirectMessage($activity))
            ->withId($this->activityId($activity))
            ->withAttachments($this->attachments($activity));
    }

    /**
     * @param  array<string, mixed>  $activity
     * @param  array<array-key, mixed>  $data
     */
    protected function actionEvent(array $activity, array $data): Action
    {
        $actionId = (string) ($data[AdaptiveCardRenderer::ACTION] ?? '');
        $input = $data[AdaptiveCardRenderer::INPUT] ?? null;

        $value = match (true) {
            $actionId === '' => json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: null,
            is_string($input) => is_scalar($data[$input] ?? null) ? (string) $data[$input] : null,
            default => is_scalar($data[AdaptiveCardRenderer::VALUE] ?? null) ? (string) $data[AdaptiveCardRenderer::VALUE] : null,
        };

        return new Action(
            thread: $this->thread($activity),
            actionId: $actionId === '' ? 'botframework_submit' : $actionId,
            user: $this->user((array) ($activity['from'] ?? [])),
            value: $value,
            messageId: isset($activity['replyToId']) ? (string) $activity['replyToId'] : null,
            eventId: $this->activityId($activity),
            raw: $activity,
            isDirectMessage: $this->isDirectMessage($activity),
        );
    }

    /**
     * @param  array<string, mixed>  $activity
     * @return iterable<int, Reaction>
     */
    protected function reactionEvents(array $activity): iterable
    {
        foreach (['reactionsAdded' => true, 'reactionsRemoved' => false] as $key => $added) {
            foreach ((array) ($activity[$key] ?? []) as $reaction) {
                $type = (string) data_get($reaction, 'type', '');

                if ($type === '') {
                    continue;
                }

                yield new Reaction(
                    thread: $this->thread($activity),
                    emoji: array_search($type, static::REACTIONS, true) ?: static::REACTION_ALIASES[$type] ?? $type,
                    user: $this->user((array) ($activity['from'] ?? [])),
                    messageId: isset($activity['replyToId']) ? (string) $activity['replyToId'] : null,
                    added: $added,
                    eventId: implode(':', array_filter([$this->activityId($activity), $added ? 'added' : 'removed', $type])),
                    raw: $activity,
                    isDirectMessage: $this->isDirectMessage($activity),
                );
            }
        }
    }

    /**
     * @param  array<string, mixed>  $activity
     * @return Collection<int, Attachment>
     */
    protected function attachments(array $activity): Collection
    {
        return collect((array) ($activity['attachments'] ?? []))
            ->filter(fn (mixed $attachment): bool => is_array($attachment))
            ->map(fn (array $attachment): ?Attachment => match (true) {
                ($attachment['contentType'] ?? null) === static::FILE_DOWNLOAD_INFO => $this->fileAttachment($attachment),
                Str::startsWith((string) ($attachment['contentType'] ?? ''), ['image/', 'video/', 'audio/']) => $this->mediaAttachment($attachment),
                default => null,
            })
            ->filter()
            ->values();
    }

    /**
     * @param  array<array-key, mixed>  $attachment
     */
    protected function fileAttachment(array $attachment): ?Attachment
    {
        $url = (string) data_get($attachment, 'content.downloadUrl', '');

        if ($url === '') {
            return null;
        }

        $name = isset($attachment['name']) ? (string) $attachment['name'] : null;
        $mimeType = $this->guessMimeType((string) data_get($attachment, 'content.fileType', '') ?: pathinfo((string) $name, PATHINFO_EXTENSION));

        return new Attachment(
            type: AttachmentType::fromMimeType($mimeType),
            mimeType: $mimeType,
            name: $name,
            id: is_string($uniqueId = data_get($attachment, 'content.uniqueId')) ? $uniqueId : null,
            url: $url,
        );
    }

    /**
     * @param  array<array-key, mixed>  $attachment
     */
    protected function mediaAttachment(array $attachment): ?Attachment
    {
        $url = (string) ($attachment['contentUrl'] ?? '');

        if ($url === '') {
            return null;
        }

        $name = isset($attachment['name']) ? (string) $attachment['name'] : null;
        $mimeType = (string) $attachment['contentType'];

        if (Str::endsWith($mimeType, '/*')) {
            $mimeType = $this->guessMimeType(pathinfo((string) $name, PATHINFO_EXTENSION), Str::before($mimeType, '/*') === 'image' ? 'image/png' : Attachment::DEFAULT_MIME_TYPE);
        }

        return new Attachment(
            type: AttachmentType::fromMimeType($mimeType),
            mimeType: $mimeType,
            name: $name,
            url: $url,
        );
    }

    protected function guessMimeType(string $extension, string $default = Attachment::DEFAULT_MIME_TYPE): string
    {
        $extension = Str::lower(Str::ltrim($extension, '.'));

        return $extension === '' ? $default : (MimeTypes::getDefault()->getMimeTypes($extension)[0] ?? $default);
    }

    public function downloadAttachment(Attachment $attachment, int $maxBytes, int $timeout): string
    {
        $url = (string) $attachment->url();
        $downloader = $this->downloader();

        return match (true) {
            $downloader->trusted($url, static::FILE_HOSTS) => $downloader->fetch($url, [], $maxBytes, $timeout),
            $downloader->trusted($url, static::CONNECTOR_HOSTS) => $downloader->fetch($url, ['Authorization' => 'Bearer '.$this->accessToken()], $maxBytes, $timeout),
            default => throw new AttachmentException('Refusing to download a Microsoft Teams attachment from an untrusted host.'),
        };
    }

    public function sendAttachment(Thread $thread, Attachment $attachment, Card|Markdown|string|null $caption = null): SentMessage
    {
        return $this->forThread($thread, function () use ($thread, $attachment, $caption): SentMessage {
            if ($attachment->type() !== AttachmentType::Image) {
                return $this->sendMessage($thread, $this->fileCard($attachment, $caption));
            }

            $activity = $caption === null ? ['type' => 'message'] : $this->activity($caption);
            $activity['attachments'] = [...(array) ($activity['attachments'] ?? []), $this->inlineImage($attachment)];

            $result = $this->api('POST', $this->activitiesPath($thread), $activity, $thread);

            return new SentMessage($thread, (string) ($result['id'] ?? ''), $result);
        });
    }

    /**
     * @return array<string, string>
     */
    protected function inlineImage(Attachment $attachment): array
    {
        if ($this->isRemote($attachment)) {
            return ['contentType' => $attachment->mediaType(), 'contentUrl' => (string) $attachment->url(), 'name' => $attachment->label()];
        }

        $contents = $attachment->contents();

        if (strlen($contents) > static::MAX_INLINE_IMAGE_BYTES) {
            throw new AttachmentException('Microsoft Teams only accepts inline images up to 1 MB. Send a larger image by URL.');
        }

        return [
            'contentType' => $attachment->mediaType(),
            'contentUrl' => 'data:'.$attachment->mediaType().';base64,'.base64_encode($contents),
            'name' => $attachment->label(),
        ];
    }

    /**
     * Bots can only share files other than images through a link, unless they upload them to OneDrive or SharePoint.
     */
    protected function fileCard(Attachment $attachment, Card|Markdown|string|null $caption): Card
    {
        if (! $this->isRemote($attachment)) {
            throw new AttachmentException('Microsoft Teams bots can only send images inline. Send other files by their public URL.');
        }

        $card = $caption instanceof Card ? $caption : Card::make($attachment->label());

        return $card->add(Actions::make(LinkButton::make('Download '.$attachment->label(), (string) $attachment->url())))
            ->withFallback($caption === null || $caption instanceof Card ? $attachment->label() : (string) $caption);
    }

    protected function isRemote(Attachment $attachment): bool
    {
        return ! $attachment->hasContents()
            && ! $attachment->isStored()
            && Str::startsWith((string) $attachment->url(), 'https://');
    }

    public function sendMessage(Thread $thread, Card|Markdown|string $content): SentMessage
    {
        return $this->forThread($thread, function () use ($thread, $content): SentMessage {
            $result = $this->api('POST', $this->activitiesPath($thread), $this->activity($content), $thread);

            return new SentMessage($thread, (string) ($result['id'] ?? ''), $result);
        });
    }

    /**
     * Teams calls these targeted messages. They only exist in channels and group chats, and expire after 24 hours.
     *
     * @see https://learn.microsoft.com/en-us/microsoftteams/platform/agents-in-teams/targeted-messages
     */
    public function sendEphemeralMessage(Thread $thread, Card|Markdown|string $content, User $to): SentMessage
    {
        if ($thread->isDirectMessage()) {
            return $this->sendMessage($thread, $content);
        }

        return $this->forThread($thread, function () use ($thread, $content, $to): SentMessage {
            $result = $this->api('POST', $this->activitiesPath($thread).'?isTargetedActivity=true', [
                ...$this->activity($content),
                'recipient' => array_filter(['id' => $to->id(), 'name' => $to->name()]),
            ], $thread);

            return new SentMessage($thread, (string) ($result['id'] ?? ''), $result);
        });
    }

    public function editMessage(Thread $thread, string $messageId, Card|Markdown|string $content): SentMessage
    {
        return $this->forThread($thread, function () use ($thread, $messageId, $content): SentMessage {
            $result = $this->api('PUT', $this->activitiesPath($thread, $messageId), [...$this->activity($content), 'id' => $messageId], $thread);

            return new SentMessage($thread, $messageId, $result);
        });
    }

    public function deleteMessage(Thread $thread, string $messageId): void
    {
        $this->api('DELETE', $this->activitiesPath($thread, $messageId), [], $thread);
    }

    public function updateStatus(Thread $thread, ThreadStatus|string|null $status = null): void
    {
        if ($status === ThreadStatus::Idle) {
            return;
        }

        $this->api('POST', $this->activitiesPath($thread), ['type' => 'typing'], $thread);
    }

    /** @see https://learn.microsoft.com/en-us/microsoftteams/platform/bots/how-to/conversations/message-reactions */
    public function addReaction(Thread $thread, string $messageId, Emoji|string $emoji): void
    {
        $this->api('PUT', $this->activitiesPath($thread, $messageId).'/reactions/'.rawurlencode($this->reactionType($emoji)), [], $thread);
    }

    public function removeReaction(Thread $thread, string $messageId, Emoji|string $emoji): void
    {
        $this->api('DELETE', $this->activitiesPath($thread, $messageId).'/reactions/'.rawurlencode($this->reactionType($emoji)), [], $thread);
    }

    protected function reactionType(Emoji|string $emoji): string
    {
        return static::REACTIONS[Emoji::unicode($emoji)] ?? (is_string($emoji) ? trim($emoji, " \t\n\r\0\x0B:") : Emoji::shortcode($emoji));
    }

    /** @see https://learn.microsoft.com/en-us/microsoftteams/platform/bots/how-to/conversations/send-proactive-messages#create-the-conversation */
    public function openDirectMessage(string $recipient): Thread
    {
        $known = $this->cache()->get($this->userCacheKey($recipient));
        $known = is_array($known) ? $known : [];
        $tenantId = (string) ($known['tenant_id'] ?? '') ?: $this->tenantId();
        $serviceUrl = (string) ($known['service_url'] ?? '') ?: $this->defaultServiceUrl();

        if ($tenantId === '' || $tenantId === static::MULTI_TENANT) {
            throw new DriverException('Opening a Microsoft Teams direct message requires the [tenant_id] connection option, or a message from the user first.');
        }

        $result = $this->api('POST', 'v3/conversations', [
            'bot' => ['id' => static::BOT_PREFIX.$this->token('app_id')],
            'members' => [['id' => $recipient]],
            'isGroup' => false,
            'tenantId' => $tenantId,
            'channelData' => ['tenant' => ['id' => $tenantId]],
        ], $serviceUrl);

        $conversation = (string) ($result['id'] ?? '');

        if ($conversation === '') {
            throw new DriverException('Unable to open a Microsoft Teams direct message.');
        }

        $this->cache()->put($this->conversationCacheKey($conversation), $serviceUrl, static::CONVERSATION_TTL);

        return new Thread($this->connection(), $conversation, directMessage: true);
    }

    /** @see https://learn.microsoft.com/en-us/microsoftteams/platform/concepts/build-and-test/deep-link-teams#deep-link-to-start-a-new-chat */
    public function deepLink(string $payload): ?string
    {
        $appId = $this->token('app_id');

        return $appId === '' ? null : 'https://teams.microsoft.com/l/chat/0/0?'.http_build_query([
            'users' => static::BOT_PREFIX.$appId,
            'message' => $payload,
        ], encoding_type: PHP_QUERY_RFC3986);
    }

    public function mention(User|string $user): Markdown
    {
        $id = $this->userId($user);
        $name = Str::remove(['<', '>', '"'], $user instanceof User ? $user->name() ?? $id : $id);

        return Markdown::make('<at id="'.Str::remove(['<', '>', '"'], $id).'">'.$name.'</at>');
    }

    /**
     * @return array<string, mixed>
     */
    protected function activity(Card|Markdown|string $content): array
    {
        if ($content instanceof Card) {
            return [
                'type' => 'message',
                'summary' => $content->fallbackText(),
                'attachments' => [['contentType' => AdaptiveCardRenderer::CONTENT_TYPE, 'content' => AdaptiveCardRenderer::render($content)]],
            ];
        }

        $entities = [];

        $text = (string) preg_replace_callback('/<at id="([^"]+)">(.*?)<\/at>/s', function (array $match) use (&$entities): string {
            $entities[] = ['type' => 'mention', 'text' => "<at>{$match[2]}</at>", 'mentioned' => ['id' => $match[1], 'name' => $match[2]]];

            return "<at>{$match[2]}</at>";
        }, $content instanceof Markdown ? $content->content() : $content);

        return [
            'type' => 'message',
            'text' => $text,
            'textFormat' => $content instanceof Markdown || $entities !== [] ? 'markdown' : 'plain',
            ...($entities === [] ? [] : ['entities' => $entities]),
        ];
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    protected function thread(array $activity, bool $startsThread = false): Thread
    {
        $conversation = (string) data_get($activity, 'conversation.id', '');
        $root = Str::contains($conversation, static::MESSAGE_ID) ? Str::after($conversation, static::MESSAGE_ID) : null;

        if ($root === null && $startsThread && $this->conversationType($activity) === 'channel') {
            $root = $this->activityId($activity);
        }

        return new Thread(
            $this->connection(),
            Str::before($conversation, static::MESSAGE_ID),
            $root === '' ? null : $root,
            directMessage: $this->isDirectMessage($activity),
        );
    }

    protected function activitiesPath(Thread $thread, ?string $activityId = null): string
    {
        $conversation = $thread->id() === null
            ? $thread->channel()->id()
            : $thread->channel()->id().static::MESSAGE_ID.$thread->id();

        return 'v3/conversations/'.rawurlencode($conversation).'/activities'.($activityId === null ? '' : '/'.rawurlencode($activityId));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function user(array $data): User
    {
        $id = (string) ($data['id'] ?? '');

        return new User(
            id: $id,
            name: isset($data['name']) && $data['name'] !== '' ? (string) $data['name'] : null,
            isBot: Str::lower((string) ($data['role'] ?? '')) === 'bot' || Str::startsWith($id, static::BOT_PREFIX),
            isSelf: $this->isSelf($id),
        );
    }

    protected function isSelf(string $id): bool
    {
        $appId = Str::lower($this->token('app_id'));
        $id = Str::lower($id);

        return $appId !== '' && ($id === $appId || $id === static::BOT_PREFIX.$appId);
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    protected function text(array $activity): string
    {
        $text = (string) ($activity['text'] ?? '');

        foreach ($this->mentionEntities($activity) as $entity) {
            $mention = (string) ($entity['text'] ?? '');

            if ($mention !== '') {
                $text = str_replace($mention, $this->isSelf((string) data_get($entity, 'mentioned.id', '')) ? '' : '@'.data_get($entity, 'mentioned.name', ''), $text);
            }
        }

        return Str::trim((string) preg_replace('/<at>(.*?)<\/at>/s', '@$1', $text));
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    protected function isMention(array $activity): bool
    {
        return array_any(
            $this->mentionEntities($activity),
            fn (array $entity): bool => $this->isSelf((string) data_get($entity, 'mentioned.id', '')),
        );
    }

    /**
     * @param  array<string, mixed>  $activity
     * @return array<int, array<array-key, mixed>>
     */
    protected function mentionEntities(array $activity): array
    {
        return array_values(array_filter(
            (array) ($activity['entities'] ?? []),
            fn (mixed $entity): bool => is_array($entity) && ($entity['type'] ?? null) === 'mention',
        ));
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    protected function isDirectMessage(array $activity): bool
    {
        return $this->conversationType($activity) === 'personal';
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    protected function conversationType(array $activity): ?string
    {
        $type = data_get($activity, 'conversation.conversationType');

        if (is_string($type) && $type !== '') {
            return $type;
        }

        return match (data_get($activity, 'conversation.isGroup')) {
            false => 'personal',
            true => data_get($activity, 'channelData.team.id') === null ? 'groupChat' : 'channel',
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    protected function activityId(array $activity): ?string
    {
        return isset($activity['id']) && $activity['id'] !== '' ? (string) $activity['id'] : null;
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    protected function timestamp(array $activity): CarbonImmutable
    {
        $timestamp = $activity['timestamp'] ?? null;

        return is_string($timestamp) && $timestamp !== ''
            ? CarbonImmutable::parse($timestamp)->utc()
            : CarbonImmutable::now('UTC');
    }

    /**
     * Teams routes each conversation through its own regional service URL, which proactive messages must reuse.
     *
     * @param  array<string, mixed>  $activity
     */
    protected function rememberConversation(array $activity): void
    {
        $serviceUrl = (string) ($activity['serviceUrl'] ?? '');

        if (! Str::startsWith($serviceUrl, 'https://')) {
            return;
        }

        $channel = $this->thread($activity)->channel()->id();
        $team = data_get($activity, 'channelData.team.id');

        $this->cache()->put($this->conversationCacheKey($channel), $serviceUrl, static::CONVERSATION_TTL);

        if (is_string($team) && $team !== '') {
            $this->rememberTeam($team, $channel, $serviceUrl);
        }

        $user = (string) data_get($activity, 'from.id', '');

        if ($user !== '' && ! $this->isSelf($user)) {
            $this->cache()->put($this->userCacheKey($user), [
                'service_url' => $serviceUrl,
                'tenant_id' => (string) (data_get($activity, 'conversation.tenantId') ?? data_get($activity, 'channelData.tenant.id') ?? ''),
                'conversation' => is_string($team) && $team !== '' ? $team : $channel,
            ], static::CONVERSATION_TTL);
        }
    }

    protected function serviceUrl(Thread $thread): string
    {
        $serviceUrl = $this->cache()->get($this->conversationCacheKey($thread->channel()->id()));

        return is_string($serviceUrl) && $serviceUrl !== '' ? $serviceUrl : $this->defaultServiceUrl();
    }

    protected function defaultServiceUrl(): string
    {
        return $this->token('service_url') ?: static::SERVICE_URL;
    }

    protected function tenantId(): string
    {
        return $this->token('tenant_id') ?: static::MULTI_TENANT;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function api(string $method, string $path, array $payload, Thread|string $serviceUrl, bool $retry = true): array
    {
        $url = Str::finish($serviceUrl instanceof Thread ? $this->serviceUrl($serviceUrl) : $serviceUrl, '/').$path;

        try {
            $response = Http::withToken($this->accessToken())
                ->acceptJson()
                ->timeout(static::API_TIMEOUT)
                ->setHandler($this->handler())
                ->retry(2, $this->rateLimitWait(...), $this->waitsOutRateLimit(...))
                ->send($method, $url, $payload === [] ? [] : ['json' => $payload])
                ->throw();
        } catch (RequestException $requestException) {
            if ($retry && $requestException->response->unauthorized()) {
                $this->cache()->forget($this->tokenCacheKey());

                return $this->api($method, $path, $payload, $serviceUrl, false);
            }

            if ($requestException->response->status() === 413) {
                throw new InvalidCardException("Bot Framework API call [{$method} {$path}] rejected the message as too large.", 413, $requestException);
            }

            throw $this->rejected($method, $path, $requestException);
        }

        $result = $response->json();

        return is_array($result) ? $result : [];
    }

    protected function rejected(string $method, string $path, RequestException $requestException): DriverRequestException
    {
        return $this->requestFailed(sprintf(
            'Bot Framework API call [%s %s] failed with status [%d] and error [%s].',
            $method,
            $path,
            $requestException->response->status(),
            (string) ($requestException->response->json('error.message') ?? $requestException->response->json('message') ?? 'unknown error'),
        ), $requestException->response);
    }

    /** @see https://learn.microsoft.com/en-us/microsoftteams/platform/bots/how-to/rate-limit */
    protected function rateLimitDelay(Response $response): ?int
    {
        if (! $response->tooManyRequests()) {
            return null;
        }

        return static::retryAfterHeader($response) ?? static::RATE_LIMIT_FALLBACK;
    }

    /** @see https://learn.microsoft.com/en-us/azure/bot-service/rest-api/bot-framework-rest-connector-authentication#bot-to-connector */
    protected function accessToken(): string
    {
        $token = $this->cache()->get($this->tokenCacheKey());

        return is_string($token) && $token !== '' ? $token : $this->freshAccessToken();
    }

    protected function freshAccessToken(): string
    {
        if ($this->token('app_id') === '' || $this->token('app_password') === '') {
            throw new DriverException('The Bot Framework connection requires the [app_id] and [app_password] options.');
        }

        try {
            $response = Http::asForm()
                ->timeout(static::API_TIMEOUT)
                ->setHandler($this->handler())
                ->post(static::LOGIN_URL.'/'.rawurlencode($this->tenantId()).'/oauth2/v2.0/token', [
                    'grant_type' => 'client_credentials',
                    'client_id' => $this->token('app_id'),
                    'client_secret' => $this->token('app_password'),
                    'scope' => static::SCOPE,
                ])
                ->throw();
        } catch (RequestException $requestException) {
            throw new DriverRequestException(sprintf(
                'Microsoft rejected the Bot Framework credentials with status [%d] and error [%s].',
                $requestException->response->status(),
                (string) $requestException->response->json('error', 'unknown error'),
            ), $requestException->response);
        } catch (ConnectionException $exception) {
            throw new DriverException('Unable to reach Microsoft to authenticate the Bot Framework connection.', previous: $exception);
        }

        $token = (string) $response->json('access_token', '');

        if ($token === '') {
            throw new DriverException('Microsoft did not issue a Bot Framework access token.');
        }

        $this->cache()->put($this->tokenCacheKey(), $token, max(60, (int) $response->json('expires_in', 3600) - 300));

        return $token;
    }

    protected function tokenCacheKey(): string
    {
        return $this->cacheKey('botframework-token', null, $this->token('app_id'), $this->tenantId(), hash('sha256', $this->token('app_password')));
    }

    protected function conversationCacheKey(string $conversation): string
    {
        return $this->cacheKey('botframework-conversation', null, $this->token('app_id'), $conversation);
    }

    protected function userCacheKey(string $user): string
    {
        return $this->cacheKey('botframework-user', null, $this->token('app_id'), $user);
    }

    protected function cache(): Repository
    {
        return Cache::store(config('converse.cache.store'));
    }
}
