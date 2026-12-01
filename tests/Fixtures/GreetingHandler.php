<?php

declare(strict_types=1);

namespace Flowgistics\ConverseMsBotframework\Tests\Fixtures;

use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\HandlesActions;
use Laravel\Converse\Contracts\HandlesMentions;

class GreetingHandler implements HandlesActions, HandlesMentions
{
    public function handleMention(Message $message): void
    {
        $message->thread()->send('Hello, '.($message->user()->name() ?? 'there').'!');
    }

    public function handleAction(Action $action): void
    {
        $action->thread()->send("You chose {$action->value()}.");
    }
}
