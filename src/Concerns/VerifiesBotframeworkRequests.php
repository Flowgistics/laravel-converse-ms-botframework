<?php

declare(strict_types=1);

namespace Flowgistics\ConverseMsBotframework\Concerns;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use JsonException;

/**
 * @see https://learn.microsoft.com/en-us/azure/bot-service/rest-api/bot-framework-rest-connector-authentication#connector-to-bot
 */
trait VerifiesBotframeworkRequests
{
    protected const string TOKEN_ISSUER = 'https://api.botframework.com';

    protected const string SIGNING_KEYS_URL = 'https://login.botframework.com/v1/.well-known/keys';

    protected const int SIGNING_KEYS_TTL = 86400;

    protected const int SIGNING_KEYS_REFRESH = 300;

    protected const int CLOCK_SKEW = 300;

    public function verify(Request $request): bool
    {
        $authorization = (string) $request->header('Authorization');
        $appId = Str::lower($this->token('app_id'));

        if ($appId === '' || ! Str::startsWith($authorization, 'Bearer ')) {
            return false;
        }

        $claims = $this->verifiedClaims(Str::after($authorization, 'Bearer '), (string) $request->json('channelId', ''));

        if ($claims === null) {
            return false;
        }

        $now = CarbonImmutable::now()->getTimestamp();
        $serviceUrl = (string) $request->json('serviceUrl', '');

        return ($claims['iss'] ?? null) === static::TOKEN_ISSUER
            && is_string($claims['aud'] ?? null) && in_array(Str::lower($claims['aud']), [$appId, "api://{$appId}", "api://botid-{$appId}"], true)
            && is_numeric($claims['exp'] ?? null) && $now <= (int) $claims['exp'] + static::CLOCK_SKEW
            && (! is_numeric($claims['nbf'] ?? null) || $now >= (int) $claims['nbf'] - static::CLOCK_SKEW)
            && ($serviceUrl === '' || (is_string($claims['serviceurl'] ?? null) && static::sameServiceUrl($serviceUrl, $claims['serviceurl'])))
            && $this->fromConfiguredTenant($request);
    }

    /**
     * A single tenant bot only accepts activities from its own tenant.
     */
    protected function fromConfiguredTenant(Request $request): bool
    {
        $tenantId = $this->token('tenant_id');

        if ($tenantId === '') {
            return true;
        }

        $activityTenantId = $request->json('conversation.tenantId') ?? $request->json('channelData.tenant.id');

        return is_string($activityTenantId) && Str::lower($activityTenantId) === Str::lower($tenantId);
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function verifiedClaims(string $jwt, string $channelId): ?array
    {
        $segments = explode('.', $jwt);

        if (count($segments) !== 3) {
            return null;
        }

        [$header, $claims] = [static::decodeSegment($segments[0]), static::decodeSegment($segments[1])];

        if ($header === null || $claims === null || ($header['alg'] ?? null) !== 'RS256' || ! is_string($header['kid'] ?? null)) {
            return null;
        }

        $key = $this->signingKey($header['kid']);
        $endorsements = $key['endorsements'] ?? null;

        if ($key === null || (is_array($endorsements) && $channelId !== '' && ! in_array($channelId, $endorsements, true))) {
            return null;
        }

        $certificate = $key['x5c'][0] ?? null;

        if (! is_string($certificate) || $certificate === '') {
            return null;
        }

        $verified = @openssl_verify(
            $segments[0].'.'.$segments[1],
            static::base64UrlDecode($segments[2]),
            "-----BEGIN CERTIFICATE-----\n".chunk_split($certificate, 64, "\n").'-----END CERTIFICATE-----',
            OPENSSL_ALGO_SHA256,
        );

        return $verified === 1 ? $claims : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function signingKey(string $kid): ?array
    {
        $key = $this->cacheKey('botframework-signing-keys', null, static::SIGNING_KEYS_URL);
        $cached = $this->cache()->get($key);

        if (! is_array($cached) || ! isset($cached['keys']) || (! isset($cached['keys'][$kid]) && CarbonImmutable::now()->getTimestamp() - (int) ($cached['fetched_at'] ?? 0) > static::SIGNING_KEYS_REFRESH)) {
            $cached = ['keys' => $this->fetchSigningKeys(), 'fetched_at' => CarbonImmutable::now()->getTimestamp()];

            $this->cache()->put($key, $cached, static::SIGNING_KEYS_TTL);
        }

        $found = $cached['keys'][$kid] ?? null;

        return is_array($found) ? $found : null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    protected function fetchSigningKeys(): array
    {
        try {
            $keys = Http::timeout(static::API_TIMEOUT)
                ->setHandler($this->handler())
                ->get(static::SIGNING_KEYS_URL)
                ->throw()
                ->json('keys', []);
        } catch (HttpClientException $exception) {
            report($exception);

            return [];
        }

        return collect(is_array($keys) ? $keys : [])
            ->filter(fn (mixed $key): bool => is_array($key) && is_string($key['kid'] ?? null))
            ->mapWithKeys(fn (array $key): array => [(string) $key['kid'] => $key])
            ->all();
    }

    protected static function sameServiceUrl(string $first, string $second): bool
    {
        return Str::lower(Str::rtrim($first, '/')) === Str::lower(Str::rtrim($second, '/'));
    }

    /**
     * @return array<string, mixed>|null
     */
    protected static function decodeSegment(string $segment): ?array
    {
        try {
            $decoded = json_decode(static::base64UrlDecode($segment), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    protected static function base64UrlDecode(string $value): string
    {
        return (string) base64_decode(strtr($value, '-_', '+/'), true);
    }
}
