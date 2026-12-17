<?php

declare(strict_types=1);

use Marko\Core\Exceptions\EventException;

describe('classNotFoundDuringDiscovery', function (): void {
    it('suggests the base package when an observer file needs a missing class', function (): void {
        $exception = EventException::classNotFoundDuringDiscovery(
            '/app/Observers/Foo.php',
            'Marko\Nope\Middleware\FooInterface',
            new Error('Interface not found'),
        );

        expect($exception->getSuggestion())->toBe('Run: composer require marko/nope');
    });
});
