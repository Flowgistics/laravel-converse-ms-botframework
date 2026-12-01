<?php

declare(strict_types=1);

arch()->preset()->php();

arch()->preset()->security();

arch('it does not leave debugging helpers behind')
    ->expect(['dd', 'ddd', 'dump', 'ray', 'var_dump'])
    ->each->not->toBeUsed();

arch('the package source declares strict types')
    ->expect('Flowgistics\ConverseMsBotframework')
    ->toUseStrictTypes();

arch('the package does not call env()')
    ->expect('Flowgistics\ConverseMsBotframework')
    ->not->toUse('env');
