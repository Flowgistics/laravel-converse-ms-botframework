<?php

declare(strict_types=1);

namespace Flowgistics\ConverseMsBotframework\Concerns;

use Illuminate\Support\Str;
use Laravel\Converse\Channel;
use Laravel\Converse\Exceptions\DriverRequestException;
use Laravel\Converse\User;

/**
 * Bots may only look up the members and channels of conversations they take part in, so the
 * driver remembers each user's conversation and each team the bot hears from.
 *
 * @see https://learn.microsoft.com/en-us/microsoftteams/platform/bots/how-to/get-teams-context
 */
trait ResolvesUsersAndChannels
{
    /**
     * Teams returns no name for the General channel so clients can localize it.
     */
    protected const string GENERAL_CHANNEL = 'General';

    public function getUser(string $id): ?User
    {
        $known = $this->cache()->get($this->userCacheKey($id));
        $conversation = is_array($known) ? (string) ($known['conversation'] ?? '') : '';

        if ($conversation === '') {
            return null;
        }

        try {
            $member = $this->api('GET', 'v3/conversations/'.rawurlencode($conversation).'/members/'.rawurlencode($id), [], (string) $known['service_url']);
        } catch (DriverRequestException $driverRequestException) {
            if ($driverRequestException->response()->notFound()) {
                return null;
            }

            throw $driverRequestException;
        }

        $username = $member['userPrincipalName'] ?? $member['email'] ?? null;

        return new User(
            id: (string) ($member['id'] ?? $id),
            name: isset($member['name']) && $member['name'] !== '' ? (string) $member['name'] : null,
            username: is_string($username) && $username !== '' ? $username : null,
            isSelf: $this->isSelf($id),
        );
    }

    public function getChannel(string $id): Channel
    {
        $team = $this->cache()->get($this->channelCacheKey($id));

        if (! is_string($team) || $team === '') {
            return new Channel($id);
        }

        $found = collect($this->teamChannels($team, $this->teams()[$team] ?? $this->defaultServiceUrl()))
            ->first(fn (array $channel): bool => ($channel['id'] ?? null) === $id);

        return new Channel($id, $found === null ? null : $this->channelName($found), false);
    }

    /**
     * Find a channel by its name, or by "Team/Channel" when several teams have a channel with the same name.
     */
    public function findChannel(string $name): ?Channel
    {
        $teamName = Str::contains($name, '/') ? Str::lower(Str::trim(Str::beforeLast($name, '/'))) : null;
        $channelName = Str::lower(Str::trim(Str::ltrim(Str::afterLast($name, '/'), '#')));

        foreach ($this->teams() as $team => $serviceUrl) {
            if ($teamName !== null && Str::lower((string) ($this->api('GET', 'v3/teams/'.rawurlencode($team), [], $serviceUrl)['name'] ?? '')) !== $teamName) {
                continue;
            }

            foreach ($this->teamChannels($team, $serviceUrl) as $channel) {
                if (($channel['id'] ?? '') !== '' && Str::lower($this->channelName($channel)) === $channelName) {
                    return new Channel((string) $channel['id'], $this->channelName($channel), false);
                }
            }
        }

        return null;
    }

    /**
     * @return array<int, array<array-key, mixed>>
     */
    protected function teamChannels(string $team, string $serviceUrl): array
    {
        $channels = $this->api('GET', 'v3/teams/'.rawurlencode($team).'/conversations', [], $serviceUrl)['conversations'] ?? [];

        return array_values(array_filter((array) $channels, is_array(...)));
    }

    /**
     * @param  array<array-key, mixed>  $channel
     */
    protected function channelName(array $channel): string
    {
        return isset($channel['name']) && $channel['name'] !== '' ? (string) $channel['name'] : static::GENERAL_CHANNEL;
    }

    protected function rememberTeam(string $team, string $channel, string $serviceUrl): void
    {
        $this->cache()->put($this->channelCacheKey($channel), $team, static::CONVERSATION_TTL);

        $teams = $this->teams();

        if (($teams[$team] ?? null) !== $serviceUrl) {
            $this->cache()->put($this->teamsCacheKey(), [...$teams, $team => $serviceUrl], static::CONVERSATION_TTL);
        }
    }

    /**
     * The teams the bot has heard from, keyed by team ID, with their service URL.
     *
     * @return array<string, string>
     */
    protected function teams(): array
    {
        $teams = $this->cache()->get($this->teamsCacheKey());

        return is_array($teams) ? array_filter($teams, fn (mixed $serviceUrl, mixed $team): bool => is_string($team) && is_string($serviceUrl), ARRAY_FILTER_USE_BOTH) : [];
    }

    protected function channelCacheKey(string $channel): string
    {
        return $this->cacheKey('botframework-channel', null, $this->token('app_id'), $channel);
    }

    protected function teamsCacheKey(): string
    {
        return $this->cacheKey('botframework-teams', null, $this->token('app_id'));
    }
}
