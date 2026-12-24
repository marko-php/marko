<?php

declare(strict_types=1);

use Marko\Authentication\Event\EmailVerifiedEvent;
use Marko\Authentication\Tests\Fixtures\VerifiableUser;

it('creates EmailVerifiedEvent with the verified user', function () {
    $user = new VerifiableUser(1, 'ada@example.com');

    $event = new EmailVerifiedEvent(
        $user,
    );

    expect($event->user)->toBe($user)
        ->and($event->getUser())->toBe($user)
        ->and(new ReflectionProperty(EmailVerifiedEvent::class, 'user')->isReadOnly())->toBeTrue();
});
