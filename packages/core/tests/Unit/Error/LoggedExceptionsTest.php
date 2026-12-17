<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Core\Error\LoggedExceptions;
use Marko\Core\RequestStateResetter;

it('knows the exceptions that were added', function (): void {
    $loggedExceptions = new LoggedExceptions();
    $exception = new RuntimeException('boom');
    $sameLooking = new RuntimeException('boom');

    $loggedExceptions->add($exception);

    expect($loggedExceptions->has($exception))->toBeTrue()
        ->and($loggedExceptions->has($sameLooking))->toBeFalse();
});

it('forgets them when the request state is reset', function (): void {
    $container = new Container();
    $loggedExceptions = new LoggedExceptions();
    $container->instance(LoggedExceptions::class, $loggedExceptions);
    $exception = new RuntimeException('boom');
    $loggedExceptions->add($exception);

    new RequestStateResetter($container)->reset();

    expect($loggedExceptions->has($exception))->toBeFalse();
});
