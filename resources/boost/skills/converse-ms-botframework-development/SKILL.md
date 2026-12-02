---
name: converse-ms-botframework-development
description: >
  Connect Laravel Converse bots to Microsoft Teams with the flowgistics/converse-ms-botframework Bot Framework driver.
license: MIT
metadata:
  author: Flowgistics
---

# Converse for Microsoft Teams

Use this skill when a Laravel application with Laravel Converse needs to answer in Microsoft Teams personal chats, group chats or channels.

## Primary Goal

- add a `botframework` connection to Converse and attach it to existing bots, without changing their handlers

## Workflow

### 1. Inspect the Laravel app context

- confirm `laravel/converse` is installed and `routes/bot.php` registers the bots
- check which bot should answer in Teams and which handlers it uses

### 2. Install and configure the driver

- `composer require flowgistics/converse-ms-botframework` (the service provider is auto-discovered)
- add a connection to `config/converse.php`:

```php
'teams' => [
    'driver' => 'botframework',
    'app_id' => env('TEAMS_APP_ID'),
    'app_password' => env('TEAMS_APP_PASSWORD'),
    'tenant_id' => env('TEAMS_TENANT_ID'),
    'service_url' => env('TEAMS_SERVICE_URL'),
    'commands' => [],
],
```

- attach it to a bot: `Converse::bot('support', SupportBot::class)->connection('teams');`
- run `php artisan converse:setup teams` to validate the credentials and write them to `.env`
- set the bot's messaging endpoint in Azure or the Teams Developer Portal to `https://{app}/converse/{bot}/{connection}`

### 3. Apply Teams behavior

- personal chats are direct messages and route to the mention handler when the bot has no direct message handler
- channel posts and their replies are threads; group chats have no threads
- mention users with `$thread->mention($user)` so Teams sends a real mention
- cards render as Adaptive Cards; pass a hand-written card with `Card::make('Fallback')->withRaw('botframework', $adaptiveCard)`
- `Select` and `RadioSelect` render with their own submit button and dispatch an `Action` with the chosen value
- `$thread->sendEphemeral()` sends a targeted message in channels and group chats, and a regular message in personal chats
- list command names under `commands` on the connection to dispatch messages that start with them to `handleCommand()`; declare them in the manifest's `commandLists` with `supportsTargetedMessages` for Teams' `/` menu
- `getUser()`, `getChannel()` and `findChannel('Team/Channel')` only work for conversations and teams the bot has received messages from

## Rules, References, and Templates

Read before executing:

- `README.md` of this package for capabilities and limits

## Examples

- A Slack support bot should also answer in Teams: add the `teams` connection above and chain `->connection('teams')` onto the existing bot.
- Send a proactive message: `Converse::directMessage('teams', $teamsUserId)->send('Your export is ready.');` with `tenant_id` configured.

## Anti-patterns

- do not build Bot Framework HTTP calls or JWT validation in the app; the driver handles authentication and verification
- do not rely on message history or finding users by name in Teams; the Bot Framework does not offer them
- do not send non-image files from local storage to Teams; send images, or other files by a public HTTPS URL
