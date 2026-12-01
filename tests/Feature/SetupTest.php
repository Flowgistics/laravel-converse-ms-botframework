<?php

declare(strict_types=1);

use Flowgistics\ConverseMsBotframework\Tests\Fixtures\GreetingHandler;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Converse\Facades\Converse;

beforeEach(function (): void {
    $this->environment = sys_get_temp_dir().'/converse-botframework-env-'.Str::random(8);

    File::makeDirectory($this->environment);
    File::put($this->environment.'/.env', "APP_KEY=base64:key\nTEAMS_APP_ID=\n");

    $this->app->useEnvironmentPath($this->environment);

    config()->set('app.url', 'https://bots.example.com');
    config()->set('converse.connections.teams', ['driver' => 'botframework']);

    Converse::bot('support', GreetingHandler::class)->connection('teams');
});

afterEach(function (): void {
    File::deleteDirectory($this->environment);
});

const NEW_APP_ID = '22222222-2222-2222-2222-222222222222';

const NEW_TENANT_ID = '33333333-3333-3333-3333-333333333333';

function fakeMicrosoftLogin(): void
{
    Http::fake([
        'login.microsoftonline.com/*' => fn (ClientRequest $request) => $request['client_secret'] === 'valid-secret'
            ? Http::response(['access_token' => 'bot-token', 'expires_in' => 3599])
            : Http::response(['error' => 'invalid_client'], 401),
    ]);
}

it('connects a new bot and prints its messaging endpoint', function (): void {
    fakeMicrosoftLogin();

    $this->artisan('converse:setup', ['connection' => 'teams'])
        ->expectsOutputToContain('Teams Developer Portal')
        ->expectsQuestion('What is the Microsoft App ID of your bot?', NEW_APP_ID)
        ->expectsQuestion('What is the client secret of your bot?', 'valid-secret')
        ->expectsQuestion('What is the tenant ID of your bot?', NEW_TENANT_ID)
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->expectsOutputToContain('https://bots.example.com/converse/support/teams')
        ->assertSuccessful();

    expect(File::get($this->environment.'/.env'))
        ->toContain('TEAMS_APP_ID="'.NEW_APP_ID.'"')
        ->toContain('TEAMS_APP_PASSWORD="valid-secret"')
        ->toContain('TEAMS_TENANT_ID="'.NEW_TENANT_ID.'"')
        ->and(config('converse.connections.teams.app_id'))->toBe(NEW_APP_ID);

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://login.microsoftonline.com/'.NEW_TENANT_ID.'/oauth2/v2.0/token');
});

it('asks again when Microsoft rejects the credentials', function (): void {
    fakeMicrosoftLogin();

    $this->artisan('converse:setup', ['connection' => 'teams'])
        ->expectsQuestion('What is the Microsoft App ID of your bot?', NEW_APP_ID)
        ->expectsQuestion('What is the client secret of your bot?', 'wrong-secret')
        ->expectsQuestion('What is the tenant ID of your bot?', NEW_TENANT_ID)
        ->expectsOutputToContain('Microsoft rejected these credentials.')
        ->expectsQuestion('What is the Microsoft App ID of your bot?', NEW_APP_ID)
        ->expectsQuestion('What is the client secret of your bot?', 'valid-secret')
        ->expectsQuestion('What is the tenant ID of your bot?', '')
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->assertSuccessful();

    expect(File::get($this->environment.'/.env'))->toContain('TEAMS_APP_PASSWORD="valid-secret"')
        ->not->toContain('TEAMS_TENANT_ID');

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://login.microsoftonline.com/botframework.com/oauth2/v2.0/token');
});

it('keeps the credentials of a bot that is already configured', function (): void {
    config()->set('converse.connections.teams', [
        'driver' => 'botframework',
        'app_id' => NEW_APP_ID,
        'app_password' => 'valid-secret',
        'tenant_id' => NEW_TENANT_ID,
    ]);

    fakeMicrosoftLogin();

    $this->artisan('converse:setup', ['connection' => 'teams'])
        ->expectsOutputToContain(NEW_APP_ID.' is already configured.')
        ->expectsConfirmation('Continue setup with '.NEW_APP_ID.'?', 'yes')
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->expectsOutputToContain('https://bots.example.com/converse/support/teams')
        ->assertSuccessful();

    expect(File::get($this->environment.'/.env'))->toBe("APP_KEY=base64:key\nTEAMS_APP_ID=\n");
});

it('asks for new credentials when the configured ones are rejected', function (): void {
    config()->set('converse.connections.teams', [
        'driver' => 'botframework',
        'app_id' => NEW_APP_ID,
        'app_password' => 'expired-secret',
        'tenant_id' => NEW_TENANT_ID,
    ]);

    fakeMicrosoftLogin();

    $this->artisan('converse:setup', ['connection' => 'teams'])
        ->doesntExpectOutputToContain('is already configured')
        ->expectsQuestion('What is the Microsoft App ID of your bot?', NEW_APP_ID)
        ->expectsQuestion('What is the client secret of your bot?', 'valid-secret')
        ->expectsQuestion('What is the tenant ID of your bot?', NEW_TENANT_ID)
        ->expectsQuestion('What is the public URL of your application?', 'https://bots.example.com')
        ->assertSuccessful();

    expect(File::get($this->environment.'/.env'))->toContain('TEAMS_APP_PASSWORD="valid-secret"');
});
