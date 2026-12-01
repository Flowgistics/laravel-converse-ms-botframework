<?php

declare(strict_types=1);

namespace Flowgistics\ConverseMsBotframework;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Laravel\Converse\ConverseManager;

class BotframeworkServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->callAfterResolving(ConverseManager::class, function (ConverseManager $manager): void {
            $manager->extend(BotframeworkDriver::PLATFORM, fn (Application $app, array $config): BotframeworkDriver => new BotframeworkDriver($config));
        });
    }
}
