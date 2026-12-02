<?php

declare(strict_types=1);

namespace Flowgistics\ConverseMsBotframework\Tests\Fixtures;

use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\HandlesActions;
use Laravel\Converse\Contracts\HandlesCommands;
use Laravel\Converse\Contracts\HandlesMentions;

class GreetingHandler implements HandlesActions, HandlesCommands, HandlesMentions
{
    public function handleMention(Message $message): void
    {
        $message->thread()->send('Hello, '.($message->user()->name() ?? 'there').'!');
    }

    public function handleCommand(Command $command): void
    {
        $command->thread()->send("Running {$command->name()} for [{$command->text()}].");
    }

    public function handleAction(Action $action): void
    {
        $action->thread()->send("You chose {$action->value()}.");
    }
}
