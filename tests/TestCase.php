<?php

declare(strict_types=1);

namespace Flowgistics\ConverseMsBotframework\Tests;

use Flowgistics\ConverseMsBotframework\BotframeworkServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\AiServiceProvider;
use Laravel\Converse\ConverseServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('database.default', 'testing');
        $app['config']->set('converse.connections.teams', [
            'driver' => 'botframework',
            'app_id' => '00000000-0000-0000-0000-00000000b07f',
            'app_password' => 'client-secret',
            'tenant_id' => '11111111-1111-1111-1111-111111111111',
        ]);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../vendor/laravel/converse/database/migrations');
        $this->loadMigrationsFrom(__DIR__.'/../vendor/laravel/ai/database/migrations');
    }

    /**
     * @param  Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            AiServiceProvider::class,
            ConverseServiceProvider::class,
            BotframeworkServiceProvider::class,
        ];
    }
}
