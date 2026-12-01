<?php

declare(strict_types=1);

namespace Flowgistics\ConverseMsBotframework\Concerns;

use Laravel\Converse\Exceptions\DriverException;
use Laravel\Converse\Setup;
use Laravel\Prompts\Elements\Element;

use function Laravel\Prompts\callout;
use function Laravel\Prompts\confirm;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

trait ConfiguresBotframeworkApp
{
    /**
     * @return array<int, string>
     */
    public function setupRequirements(): array
    {
        return [
            'A Microsoft 365 tenant that allows custom Teams apps',
            'An Azure Bot or a bot registered in the Teams Developer Portal',
        ];
    }

    public function setup(Setup $setup): void
    {
        $current = $this->currentAppId();

        if ($current !== null) {
            info("<comment>{$current}</comment> <info>is already configured.</info>");
        }

        $botframework = $current !== null && confirm("Continue setup with {$current}?", hint: 'Choose no to connect a different bot.')
            ? $this
            : $this->askForCredentials();

        $url = $setup->webhookUrl();

        $setup->writeEnvironment(array_filter([
            'app_id' => $botframework->token('app_id'),
            'app_password' => $botframework->token('app_password'),
            'tenant_id' => $botframework->token('tenant_id'),
        ], fn (string $value): bool => $value !== ''));

        $setup->finish('Your Microsoft Teams bot is ready', [
            Element::numberedList([
                "Set the bot's messaging endpoint to <comment>{$url}</comment>",
                'Enable the Microsoft Teams channel on the bot',
                'Add the bot to a Teams app manifest and install it in Teams',
            ]),
        ]);
    }

    protected function askForCredentials(): static
    {
        callout('Create your Microsoft Teams bot', [
            Element::numberedList([
                'Open Tools > Bot management in the '.Element::link('https://dev.teams.microsoft.com/tools/bots', 'Teams Developer Portal').' or create an '.Element::link('https://portal.azure.com/#create/Microsoft.AzureBot', 'Azure Bot'),
                'Create a single tenant bot and copy its Microsoft App ID',
                'Create a client secret for the app registration',
                'Copy the Directory (tenant) ID of the app registration',
            ]),
        ]);

        while (true) {
            $appId = text(
                label: 'What is the Microsoft App ID of your bot?',
                placeholder: '00000000-0000-0000-0000-000000000000',
                required: true,
                validate: fn (string $value): ?string => static::isUuid($value) ? null : 'A Microsoft App ID looks like [00000000-0000-0000-0000-000000000000].',
                transform: fn (string $value): string => trim($value),
            );

            $secret = password(
                label: 'What is the client secret of your bot?',
                required: true,
                transform: fn (string $value): string => trim($value),
            );

            $tenantId = text(
                label: 'What is the tenant ID of your bot?',
                placeholder: '00000000-0000-0000-0000-000000000000',
                hint: 'Leave empty for a legacy multi-tenant bot.',
                validate: fn (string $value): ?string => trim($value) === '' || static::isUuid($value) ? null : 'A tenant ID looks like [00000000-0000-0000-0000-000000000000].',
                transform: fn (string $value): string => trim($value),
            );

            $botframework = $this->withConfig(['app_id' => $appId, 'app_password' => $secret, 'tenant_id' => $tenantId]);

            try {
                $botframework->freshAccessToken();

                return $botframework;
            } catch (DriverException) {
                error('Microsoft rejected these credentials.');
            }
        }
    }

    protected function currentAppId(): ?string
    {
        if ($this->token('app_id') === '' || $this->token('app_password') === '') {
            return null;
        }

        try {
            $this->freshAccessToken();
        } catch (DriverException) {
            return null;
        }

        return $this->token('app_id');
    }

    protected static function isUuid(string $value): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', trim($value)) === 1;
    }
}
