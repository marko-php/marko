<?php

declare(strict_types=1);

use Marko\Session\Exceptions\SessionException;
use Marko\Session\Exceptions\SessionNotStartedException;
use Marko\Session\Middleware\SessionMiddleware;

it('extends SessionException', function () {
    $exception = SessionNotStartedException::forOperation('get');

    expect($exception)->toBeInstanceOf(SessionException::class);
});

it('includes operation in message', function () {
    $exception = SessionNotStartedException::forOperation('get');

    expect($exception->getMessage())->toBe("Session not started: Cannot perform 'get'");
});

it('includes context', function () {
    $exception = SessionNotStartedException::forOperation('set');

    expect($exception->getContext())->toBe(
        'Attempted to access session data while no session was available: SessionMiddleware has not run for this request, or no request is being handled',
    );
});

it('includes suggestion', function () {
    $exception = SessionNotStartedException::forOperation('remove');

    expect($exception->getSuggestion())->toBe(
        'Make sure ' . SessionMiddleware::class . ' runs before the code that uses the session. A command or a queue job has no session',
    );
});

it('suggests SessionMiddleware instead of starting the session', function () {
    $exception = SessionNotStartedException::forOperation('get');

    expect($exception->getSuggestion())->toContain(SessionMiddleware::class)
        ->not->toContain('start()')
        ->and($exception->getContext())->not->toContain('start()');
});
