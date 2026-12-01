<?php

declare(strict_types=1);

use Flowgistics\ConverseMsBotframework\Tests\TestCase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

pest()->extend(TestCase::class)->in('Feature', 'Unit');

const TEAMS_APP_ID = '00000000-0000-0000-0000-00000000b07f';

const TEAMS_TENANT_ID = '11111111-1111-1111-1111-111111111111';

const TEAMS_SERVICE_URL = 'https://smba.trafficmanager.net/emea/11111111-1111-1111-1111-111111111111/';

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function activity(string $name, array $overrides = []): array
{
    return array_replace_recursive(File::json(__DIR__."/Fixtures/teams/{$name}.json"), $overrides);
}

/**
 * @param  array<string, mixed>  $responses
 */
function fakeBotframework(array $responses = []): void
{
    Http::fake([
        'login.microsoftonline.com/*' => Http::response(['token_type' => 'Bearer', 'expires_in' => 3599, 'access_token' => 'bot-token']),
        ...$responses + ['smba.trafficmanager.net/*' => Http::response(['id' => '1764583230000'])],
    ]);
}

/**
 * @return array{private_key: string, x5c: string}
 */
function signingCertificate(): array
{
    static $certificate = null;

    if ($certificate === null) {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $x509 = openssl_csr_sign(openssl_csr_new(['commonName' => 'converse-botframework-tests'], $key), null, $key, 1);

        openssl_pkey_export($key, $privateKey);
        openssl_x509_export($x509, $pem);

        $certificate = [
            'private_key' => $privateKey,
            'x5c' => preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem),
        ];
    }

    return $certificate;
}

/**
 * @param  array<int, string>|null  $endorsements
 * @return array<string, mixed>
 */
function signingKeys(?array $endorsements = ['msteams'], string $kid = 'test-key'): array
{
    return ['keys' => [array_filter([
        'kty' => 'RSA',
        'use' => 'sig',
        'kid' => $kid,
        'x5c' => [signingCertificate()['x5c']],
        'endorsements' => $endorsements,
    ], fn (mixed $value): bool => $value !== null)]];
}

/**
 * @param  array<string, mixed>  $claims
 * @param  array<string, mixed>  $header
 */
function botframeworkJwt(array $claims = [], array $header = [], ?string $privateKey = null): string
{
    $encode = fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');

    $unsigned = $encode((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'test-key', ...$header]))
        .'.'.$encode((string) json_encode([
            'serviceurl' => TEAMS_SERVICE_URL,
            'iss' => 'https://api.botframework.com',
            'aud' => TEAMS_APP_ID,
            'nbf' => time() - 60,
            'exp' => time() + 3600,
            ...$claims,
        ]));

    openssl_sign($unsigned, $signature, $privateKey ?? signingCertificate()['private_key'], OPENSSL_ALGO_SHA256);

    return $unsigned.'.'.$encode($signature);
}
