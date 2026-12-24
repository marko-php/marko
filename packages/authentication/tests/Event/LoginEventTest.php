<?php

declare(strict_types=1);

use Marko\Authentication\Event\LoginEvent;
use Marko\Testing\Fake\FakeAuthenticatable;

it('creates LoginEvent with user and guard name', function () {
    $user = new FakeAuthenticatable(1);

    $event = new LoginEvent(
        $user,
        'web',
    );

    expect($event->user)->toBe($user)
        ->and($event->guard)->toBe('web');
});

it('creates LoginEvent with remember flag', function () {
    $user = new FakeAuthenticatable(1);

    $eventWithRemember = new LoginEvent(
        $user,
        'web',
        true,
    );

    $eventWithoutRemember = new LoginEvent(
        $user,
        'web',
        false,
    );

    expect($eventWithRemember->remember)->toBeTrue()
        ->and($eventWithoutRemember->remember)->toBeFalse();
});
