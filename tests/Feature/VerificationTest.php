<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Jobs\HandleInboundEvent;

beforeEach(function (): void {
    $this->driver = Converse::connection('teams');
});

function fakeSigningKeys(mixed $response = null): void
{
    Http::fake(['login.botframework.com/*' => $response ?? Http::response(signingKeys())]);
}

function teamsRequest(?string $token, array $payload = []): Request
{
    $request = Request::create('/converse/support/teams', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode($payload ?: activity('personal_message')));

    if ($token !== null) {
        $request->headers->set('Authorization', "Bearer {$token}");
    }

    return $request;
}

it('accepts activities signed by the Bot Framework connector', function (): void {
    fakeSigningKeys();

    expect($this->driver->verify(teamsRequest(botframeworkJwt())))->toBeTrue();

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://login.botframework.com/v1/.well-known/keys');
});

it('accepts the application id uri audiences', function (string $audience): void {
    fakeSigningKeys();

    expect($this->driver->verify(teamsRequest(botframeworkJwt(['aud' => $audience]))))->toBeTrue();
})->with([
    'api uri' => 'api://'.TEAMS_APP_ID,
    'bot id uri' => 'api://botid-'.TEAMS_APP_ID,
    'upper case' => strtoupper(TEAMS_APP_ID),
]);

it('caches the signing keys between requests', function (): void {
    fakeSigningKeys();

    $this->driver->verify(teamsRequest(botframeworkJwt()));
    $this->driver->verify(teamsRequest(botframeworkJwt()));

    Http::assertSentCount(1);
});

it('rejects requests without a bearer token', function (): void {
    fakeSigningKeys();

    expect($this->driver->verify(teamsRequest(null)))->toBeFalse()
        ->and($this->driver->verify(teamsRequest('not-a-jwt')))->toBeFalse();

    Http::assertNothingSent();
});

it('rejects tokens with invalid claims', function (array $claims): void {
    fakeSigningKeys();

    expect($this->driver->verify(teamsRequest(botframeworkJwt($claims))))->toBeFalse();
})->with([
    'another audience' => [['aud' => '99999999-9999-9999-9999-999999999999']],
    'another issuer' => [['iss' => 'https://sts.windows.net/'.TEAMS_TENANT_ID.'/']],
    'expired' => [fn (): array => ['exp' => time() - 600]],
    'not yet valid' => [fn (): array => ['nbf' => time() + 600]],
    'without expiry' => [['exp' => null]],
    'another service url' => [['serviceurl' => 'https://evil.example.com/']],
    'without service url' => [['serviceurl' => null]],
]);

it('tolerates five minutes of clock skew', function (): void {
    fakeSigningKeys();

    expect($this->driver->verify(teamsRequest(botframeworkJwt(['exp' => time() - 120, 'nbf' => time() + 120]))))->toBeTrue();
});

it('rejects tokens signed by another key', function (): void {
    fakeSigningKeys();

    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $privateKey);

    expect($this->driver->verify(teamsRequest(botframeworkJwt(privateKey: $privateKey))))->toBeFalse();
});

it('rejects tokens that are not signed with RS256', function (): void {
    fakeSigningKeys();

    expect($this->driver->verify(teamsRequest(botframeworkJwt(header: ['alg' => 'none']))))->toBeFalse()
        ->and($this->driver->verify(teamsRequest(botframeworkJwt(header: ['alg' => 'HS256']))))->toBeFalse();
});

it('rejects keys that are not endorsed for the activity channel', function (): void {
    fakeSigningKeys();

    expect($this->driver->verify(teamsRequest(botframeworkJwt(), activity('personal_message', ['channelId' => 'webchat']))))->toBeFalse();
});

it('refreshes the signing keys when an unknown key signed the token', function (): void {
    fakeSigningKeys(Http::sequence()
        ->push(signingKeys(kid: 'old-key'))
        ->push(signingKeys(kid: 'new-key')));

    $this->driver->verify(teamsRequest(botframeworkJwt(header: ['kid' => 'old-key'])));

    $this->travel(10)->minutes();

    expect($this->driver->verify(teamsRequest(botframeworkJwt(header: ['kid' => 'new-key']))))->toBeTrue();

    Http::assertSentCount(2);
});

it('does not refetch the signing keys for every unknown key', function (): void {
    fakeSigningKeys();

    $this->driver->verify(teamsRequest(botframeworkJwt()));

    expect($this->driver->verify(teamsRequest(botframeworkJwt(header: ['kid' => 'unknown']))))->toBeFalse();

    Http::assertSentCount(1);
});

it('rejects every request when the signing keys cannot be fetched', function (): void {
    fakeSigningKeys(Http::response(status: 500));

    expect($this->driver->verify(teamsRequest(botframeworkJwt())))->toBeFalse();
});

it('rejects every request without a configured app id', function (): void {
    fakeSigningKeys();

    config()->set('converse.connections.teams.app_id', null);
    app(ConverseManager::class)->forgetInstance('teams');

    expect(Converse::connection('teams')->verify(teamsRequest(botframeworkJwt())))->toBeFalse();
});

it('acknowledges verified webhooks and queues the activity', function (): void {
    fakeSigningKeys();

    Bus::fake([HandleInboundEvent::class]);

    Converse::bot('support')->connection('teams');

    $this->postJson('/converse/support/teams', activity('personal_message'), ['Authorization' => 'Bearer '.botframeworkJwt()])
        ->assertNoContent();

    Bus::assertDispatched(
        HandleInboundEvent::class,
        fn (HandleInboundEvent $job): bool => $job->bot() === 'support'
            && $job->chatConnection() === 'teams'
            && $job->payload()['id'] === '1764583200000',
    );
});

it('rejects unsigned webhooks', function (): void {
    fakeSigningKeys();

    Bus::fake([HandleInboundEvent::class]);

    Converse::bot('support')->connection('teams');

    $this->postJson('/converse/support/teams', activity('personal_message'))->assertNotFound();

    Bus::assertNotDispatched(HandleInboundEvent::class);
});

it('rejects malformed tokens', function (string $token): void {
    fakeSigningKeys();

    expect($this->driver->verify(teamsRequest($token)))->toBeFalse();
})->with([
    'invalid json' => 'bm90LWpzb24.bm90LWpzb24.c2lnbmF0dXJl',
    'json scalar' => 'MTIz.MTIz.c2lnbmF0dXJl',
    'without key id' => fn (): string => botframeworkJwt(header: ['kid' => null]),
]);

it('rejects keys without a certificate', function (): void {
    $keys = signingKeys();
    unset($keys['keys'][0]['x5c']);

    fakeSigningKeys(Http::response($keys));

    expect($this->driver->verify(teamsRequest(botframeworkJwt())))->toBeFalse();
});

it('rejects activities from other tenants', function (array $activity): void {
    fakeSigningKeys();

    expect($this->driver->verify(teamsRequest(botframeworkJwt(), $activity)))->toBeFalse();
})->with([
    'other tenant' => [fn (): array => activity('personal_message', ['conversation' => ['tenantId' => '99999999-9999-9999-9999-999999999999'], 'channelData' => ['tenant' => ['id' => '99999999-9999-9999-9999-999999999999']]])],
    'no tenant' => [function (): array {
        $activity = activity('personal_message');
        unset($activity['conversation']['tenantId'], $activity['channelData']);

        return $activity;
    }],
]);

it('accepts the configured tenant in any case', function (): void {
    fakeSigningKeys();

    $activity = activity('channel_mention', ['conversation' => ['tenantId' => null], 'channelData' => ['tenant' => ['id' => strtoupper(TEAMS_TENANT_ID)]]]);

    expect($this->driver->verify(teamsRequest(botframeworkJwt(), $activity)))->toBeTrue();
});

it('accepts activities from every tenant without a configured tenant', function (): void {
    config()->set('converse.connections.teams.tenant_id', null);
    app(ConverseManager::class)->forgetInstance('teams');
    fakeSigningKeys();

    $activity = activity('personal_message', ['conversation' => ['tenantId' => '99999999-9999-9999-9999-999999999999']]);

    expect(Converse::connection('teams')->verify(teamsRequest(botframeworkJwt(), $activity)))->toBeTrue();
});
