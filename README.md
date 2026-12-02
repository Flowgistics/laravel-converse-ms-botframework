<div align="center">
    <h1>Converse for Microsoft Teams</h1>
</div>

<p align="center">
    <a href="https://packagist.org/packages/flowgistics/converse-ms-botframework"><img src="https://img.shields.io/packagist/v/flowgistics/converse-ms-botframework.svg?style=flat-square" alt="Packagist"></a>
    <a href="https://packagist.org/packages/flowgistics/converse-ms-botframework"><img src="https://img.shields.io/packagist/php-v/flowgistics/converse-ms-botframework.svg?style=flat-square" alt="PHP from Packagist"></a>
    <a href="https://github.com/flowgistics/converse-ms-botframework/actions"><img alt="GitHub Workflow Status (main)" src="https://img.shields.io/github/actions/workflow/status/flowgistics/converse-ms-botframework/tests.yml?branch=main&label=Tests&style=flat-square"></a>
    <a href="https://packagist.org/packages/flowgistics/converse-ms-botframework"><img src="https://img.shields.io/packagist/dt/flowgistics/converse-ms-botframework.svg?style=flat-square" alt="Total Downloads"></a>
</p>

A Microsoft Teams driver for [Laravel Converse](https://github.com/laravel/converse), built on the Microsoft Bot Framework. Your existing Converse bots, handlers, agents, cards and approvals work in Teams personal chats, group chats and channels.

```php
use Laravel\Converse\Facades\Converse;

Converse::bot('support', SupportBot::class)
    ->connection('slack')
    ->connection('teams');
```

## Requirements

- PHP 8.4+
- Laravel 13.38+
- Laravel Converse 1.x
- A Microsoft 365 tenant that allows custom Teams apps

## Installation

Install [Laravel Converse](https://github.com/laravel/converse) first, then require the driver:

```bash
composer require flowgistics/converse-ms-botframework
```

The service provider is discovered automatically and registers the `botframework` driver with Converse.

## Configuration

Add a connection that uses the `botframework` driver to `config/converse.php`:

```php
'connections' => [

    'teams' => [
        'driver' => 'botframework',
        'app_id' => env('TEAMS_APP_ID'),
        'app_password' => env('TEAMS_APP_PASSWORD'),
        'tenant_id' => env('TEAMS_TENANT_ID'),
        'service_url' => env('TEAMS_SERVICE_URL'),
        'commands' => [],
    ],

],
```

| Option | Description |
| --- | --- |
| `app_id` | The Microsoft App ID (client ID) of your bot. |
| `app_password` | A client secret of the bot's app registration. |
| `tenant_id` | The Directory (tenant) ID of a single tenant bot. Activities from other tenants are rejected. Leave it empty for a legacy multi-tenant bot. |
| `service_url` | Optional. The Bot Connector URL used for conversations the bot has not heard from yet. Defaults to `https://smba.trafficmanager.net/teams/`. |
| `commands` | Optional. The command names, without a slash, that are dispatched to your command handler. |

Then add the connection to a bot in `routes/bot.php`:

```php
Converse::bot('support', SupportBot::class)->connection('teams');
```

### Creating the bot in Microsoft Teams

1. Create a single tenant bot in the [Teams Developer Portal](https://dev.teams.microsoft.com/tools/bots) under **Tools** > **Bot management**, or create an [Azure Bot](https://portal.azure.com/#create/Microsoft.AzureBot) resource.
2. Copy the Microsoft App ID, create a client secret and copy the Directory (tenant) ID of the app registration.
3. Run the setup command. It validates the credentials against Microsoft and writes them to your `.env` file:

```bash
php artisan converse:setup teams
```

4. Set the bot's **messaging endpoint** to the URL the setup command prints, which is `https://your-app.com/converse/{bot}/{connection}`. Microsoft must be able to reach this URL, so expose your local application through a tunnel such as `herd share` or `ngrok` during development, and update the endpoint whenever the tunnel URL changes.
5. Enable the **Microsoft Teams** channel on the bot. Bots created in the Teams Developer Portal have it enabled already.

Webhooks are acknowledged right away and handled on your queue, so make sure a queue worker is running.

### Installing the bot in Teams

A bot only appears in Teams as part of a Teams app:

1. In the [Teams Developer Portal](https://dev.teams.microsoft.com/apps), open **Apps** > **New app** and fill in its **Basic information**.
2. Under **App features** > **Bot**, select your bot and enable the **Personal**, **Team** and **Group chat** scopes.
3. Click **Preview in Teams**, or download the app package under **Publish** and upload it in Teams through **Apps** > **Manage your apps** > **Upload an app**.

If Teams does not let you upload the app, a Teams administrator must allow custom apps through **Teams apps** > **Setup policies** > **Upload custom apps** in the Teams admin center.

Users talk to the bot by sending it any message in a personal chat. In channels and group chats, they @mention the bot.

## How Teams Maps to Converse

| Teams | Converse |
| --- | --- |
| Personal chat with the bot | A direct message. With no direct message handler, it routes to your mention handler, since every message in it is addressed to the bot. |
| Group chat | A channel without threads. The bot only hears messages that @mention it. |
| Team channel | A channel. Each post and its replies form a thread, and the bot replies inside it. |
| @mention of the bot | `$message->isMention()`. The mention is removed from `$message->text()`. |
| Card button or select | An `Action` event with the button's ID and value. |
| Reaction | A `Reaction` event. Reactions that match a Converse `Emoji` arrive as that emoji, others as their Teams reaction ID. |
| Edited or deleted message | `MessageUpdated` and `MessageDeleted` events. |

In channels and group chats, Teams only delivers messages that @mention the bot unless the app requests the resource-specific consent permission `ChannelMessage.Read.Group` or `ChatMessage.Read.Chat` in its manifest.

## Capabilities

The driver supports sending, editing and deleting messages, ephemeral messages, typing indicators, adding and removing reactions, downloading inbound attachments, sending images, opening direct messages, looking up users and channels, commands and account linking deep links.

```php
$thread->send('Plain text');
$thread->send(Markdown::make('**Markdown** with a [link](https://laravel.com)'));
$thread->send('Hello, '.$thread->mention($message->user()));

$sent = $thread->send('Working on it...');
$sent->edit('Done!');
$sent->addReaction(Emoji::Check);

$thread->updateStatus();
```

Microsoft Teams has no Bot Framework API for message history or finding users by name, so the driver does not support those capabilities.

### Ephemeral Messages

In channels and group chats, ephemeral messages are sent as Teams [targeted messages](https://learn.microsoft.com/en-us/microsoftteams/platform/agents-in-teams/targeted-messages), which only the recipient can see. Teams removes them after 24 hours. In a personal chat, an ephemeral message is a regular message:

```php
$thread->sendEphemeral('Only you can see this.', $message->user());
```

### Commands

List the commands of your bot on the connection:

```php
'teams' => [
    'driver' => 'botframework',
    // ...
    'commands' => ['summarize', 'status'],
],
```

A message that starts with a command, with or without a slash, is dispatched to your bot's `handleCommand()` method instead of its message handlers. The rest of the message is available through `$command->text()`. In channels and group chats, users @mention the bot before the command.

To have Teams suggest the commands when users type `/`, add them to the `commandLists` of the bot in your Teams app manifest. Teams requires `supportsTargetedMessages` for these commands:

```json
"bots": [
    {
        "botId": "your-app-id",
        "scopes": ["personal", "team", "groupChat"],
        "supportsTargetedMessages": true,
        "commandLists": [
            {
                "scopes": ["personal", "team", "groupChat"],
                "triggers": ["slash"],
                "commands": [{ "title": "summarize", "description": "Summarize the conversation" }]
            }
        ]
    }
]
```

### Users and Channels

The driver may look up users and channels of the conversations and teams it has received messages from:

```php
$thread->getUser($message->user());

$channel = Converse::connection('teams')->getChannel($channelId);
$channel = Converse::connection('teams')->findChannel('Releases');
$channel = Converse::connection('teams')->findChannel('Engineering/Releases');
```

Users include their name and sign-in name. `findChannel()` accepts a channel name, or the team and channel name when several teams have a channel with the same name. The General channel is named `General`.

### Cards

Converse cards render as [Adaptive Cards](https://adaptivecards.microsoft.com) 1.5. Titles and text become text blocks, fields become a fact set, tables become an Adaptive Card table, buttons become `Action.Submit` actions and link buttons become `Action.OpenUrl` actions. Fenced code renders in a monospace font.

Teams inputs never submit on their own, so a `Select` or `RadioSelect` renders as a choice set with its own submit button. Clicking it dispatches an `Action` whose value is the chosen option.

You may send a hand-written Adaptive Card through the `botframework` raw payload. The card's fallback text is used as the notification summary:

```php
$thread->send(Card::make('Weekly report')->withRaw('botframework', [
    'type' => 'AdaptiveCard',
    'version' => '1.5',
    'body' => [['type' => 'TextBlock', 'text' => 'Weekly report', 'size' => 'Large']],
]));
```

An `Action.Submit` on a raw card without Converse's own data dispatches an `Action` with the ID `botframework_submit` and the submitted data as a JSON value.

### Attachments

Files users share in personal chats and images they paste are downloaded and staged by Converse like on any other platform. Files shared in channels and group chats live in SharePoint and are not delivered to bots.

Bots can only send images inline. Images up to 1 MB are sent as part of the message, and larger images may be sent by their public URL. Other files are sent as a card with a download button when they have a public HTTPS URL:

```php
$thread->sendAttachment(Attachment::fromPath(storage_path('chart.png')), 'This week');
$thread->sendAttachment(Attachment::fromUrl('https://example.com/report.pdf', 'report.pdf', 'application/pdf'));
```

### Proactive Messages

Teams routes each conversation through a regional service URL. The driver remembers the service URL of every conversation and user it hears from in Converse's cache store, so scheduled messages and other proactive messages reach the right region. Set `service_url` when your bot must message conversations it has never heard from.

Opening a direct message with a user requires `tenant_id`, or a message from that user first:

```php
Converse::directMessage('teams', $teamsUserId)->send('Your export is ready.');
```

## Security

Every webhook must carry a JSON Web Token signed by the Bot Framework. The driver validates its signature against Microsoft's published signing keys, along with its issuer, audience, expiry, the channel endorsement of the key and the service URL of the activity. When `tenant_id` is configured, activities from other tenants are rejected as well. Requests that fail validation receive a `404` response.

The driver supports the Microsoft public cloud. The Bot Framework Emulator and sovereign clouds are not supported.

## Troubleshooting

- **Webhooks receive a `404` response.** The request did not carry a valid Bot Framework token. Requests you send yourself always fail validation. When requests from Teams fail, make sure `app_id` matches the Microsoft App ID of the bot and `tenant_id` matches the tenant you use Teams in.
- **The bot receives messages but never replies.** Make sure a queue worker is running and check your application log. A single tenant bot needs `tenant_id`, otherwise Microsoft rejects its access token.
- **The bot does not respond in a channel.** Teams only delivers channel and group chat messages that @mention the bot.

## Testing

```bash
composer test
```

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

## Contributing

Thank you for considering contributing! Please review our [contributing guide](.github/CONTRIBUTING.md) to get started.

## Security Vulnerabilities

Please review [our security policy](.github/SECURITY.md) on how to report security vulnerabilities.

## Credits

- [Flowgistics](https://github.com/flowgistics)
- [All Contributors](../../contributors)

## License

Converse for Microsoft Teams is open-sourced software licensed under the [MIT license](LICENSE.md).
