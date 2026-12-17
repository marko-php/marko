<?php

declare(strict_types=1);

namespace Marko\Authentication\Tests\Unit\Guard;

use Closure;
use LogicException;
use Marko\Authentication\Contracts\ImpersonationGuardInterface;
use Marko\Authentication\Contracts\PasswordConfirmationInterface;
use Marko\Authentication\Event\ImpersonationStartedEvent;
use Marko\Authentication\Event\ImpersonationStoppedEvent;
use Marko\Authentication\Exceptions\AuthException;
use Marko\Authentication\Guard\SessionGuard;
use Marko\Authentication\Tests\Fixtures\ImpersonationNumericProvider;
use Marko\Authentication\Tests\Fixtures\ImpersonationWorld;
use Marko\Authentication\Tests\Fixtures\RecordingPrimaryReadScope;
use Marko\Authentication\Tests\Fixtures\ScopeObservingUserProvider;
use Marko\Authentication\Tests\Fixtures\VersionedUser;
use Marko\Session\Config\SessionConfig;
use Marko\Session\Contracts\SessionHandlerInterface;
use Marko\Session\Session;
use Marko\Testing\Fake\FakeAuthenticatable;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeSession;
use Marko\Testing\Fake\FakeUserProvider;

it('returns the target as user and the administrator as impersonator', function (): void {
    $world = new ImpersonationWorld();
    $guard = $world->loggedInGuard();

    $guard->impersonate($world->target);

    $nextRequest = $world->guard();

    expect($guard->user())->toBe($world->target)
        ->and($guard->impersonator())->toBe($world->admin)
        ->and($guard->isImpersonating())->toBeTrue()
        ->and($nextRequest->user())->toBe($world->target)
        ->and($nextRequest->id())->toBe(2)
        ->and($nextRequest->impersonator())->toBe($world->admin)
        ->and($nextRequest->isImpersonating())->toBeTrue();
});

it('is not impersonating without an impersonation', function (): void {
    $world = new ImpersonationWorld();
    $guest = $world->guard();
    $loggedIn = $world->loggedInGuard();
    $outsideRequest = new SessionGuard(
        session: new Session(
            $this->createStub(SessionHandlerInterface::class),
            new SessionConfig(new FakeConfigRepository()),
        ),
        provider: $world->provider,
        name: 'web',
    );

    try {
        $outsideRequest->user();
    } catch (AuthException $expected) {
        // The message impersonator() has to repeat
    }

    expect($guest->isImpersonating())->toBeFalse()
        ->and($guest->impersonator())->toBeNull()
        ->and($loggedIn->isImpersonating())->toBeFalse()
        ->and($loggedIn->impersonator())->toBeNull()
        ->and($outsideRequest->isImpersonating())->toBeFalse()
        ->and(fn () => $outsideRequest->impersonator())->toThrow(AuthException::class, $expected->getMessage());
});

it('deletes the old session and starts a new session id when impersonation starts', function (): void {
    $world = new ImpersonationWorld();
    $guard = $world->loggedInGuard();
    $idBefore = $world->session->getId();
    $world->session->deleteOldSessionArguments = [];

    $guard->impersonate($world->target);

    expect($world->session->deleteOldSessionArguments)->toBe([true])
        ->and($world->session->getId())->not->toBe($idBefore);
});

it('dispatches only the started event when impersonation starts', function (): void {
    $world = new ImpersonationWorld();
    $guard = $world->loggedInGuard();
    $seen = [];
    $world->events->beforeDispatch = function () use ($guard, &$seen): void {
        $seen = [$guard->user(), $guard->impersonator()];
    };

    $guard->impersonate($world->target);

    /** @var ImpersonationStartedEvent $event */
    $event = $world->events->dispatched[0];

    expect($world->events->dispatched)->toHaveCount(1)
        ->and($event)->toBeInstanceOf(ImpersonationStartedEvent::class)
        ->and($event->impersonator)->toBe($world->admin)
        ->and($event->target)->toBe($world->target)
        ->and($event->guard)->toBe('web')
        ->and($seen)->toBe([$world->target, $world->admin]);
});

it('forgets the password confirmation before the started event', function (): void {
    $world = new ImpersonationWorld();
    $guard = $world->loggedInGuard();
    $world->session->set(PasswordConfirmationInterface::SESSION_KEY, 1_700_000_000);
    $world->events->beforeDispatch = function (): never {
        throw new LogicException('An observer failed');
    };

    expect(fn () => $guard->impersonate($world->target))->toThrow(LogicException::class, 'An observer failed')
        ->and($world->session->has(PasswordConfirmationInterface::SESSION_KEY))->toBeFalse();
});

it(
    'leaves remember tokens and the remember cookie untouched when impersonation starts',
    function (bool $deviceStorage): void {
        $world = new ImpersonationWorld($deviceStorage);
        $world->guard()->login($world->admin, remember: true);
        $guard = $world->guard();
        $cookie = $world->cookies->get('remember_web');
        $adminToken = $world->admin->getRememberToken();
        $adminTokens = $world->storage->tokensFor('web', 1);
        $tokenUpdate = $world->provider->lastRememberTokenUpdate;

        $guard->impersonate($world->target);

        expect($cookie)->not->toBeNull()
            ->and($world->cookies->get('remember_web'))->toBe($cookie)
            ->and($world->admin->getRememberToken())->toBe($adminToken)
            ->and($world->storage->tokensFor('web', 1))->toBe($adminTokens)
            ->and($world->storage->tokensFor('web', 2))->toBeEmpty()
            ->and($world->target->getRememberToken())->toBeNull()
            ->and($world->provider->lastRememberTokenUpdate)->toBe($tokenUpdate);
    },
)->with([
    'column token' => [false],
    'device token storage' => [true],
]);

it('keeps a user with a session version impersonated in the next request', function (): void {
    $world = new ImpersonationWorld();
    $world->admin->setSessionVersion('administrator-version');
    $world->target->setSessionVersion('target-version');
    $guard = $world->loggedInGuard();

    $guard->impersonate($world->target);

    $nextRequest = $world->guard();

    expect($nextRequest->user())->toBe($world->target)
        ->and($nextRequest->impersonator())->toBe($world->admin);
});

it('cancels a pending login challenge when impersonation starts', function (): void {
    $world = new ImpersonationWorld();
    $guard = $world->loggedInGuard();
    $world->session->set('auth_web_challenge_user_id', 2);
    $world->session->set('auth_web_challenge_name', 'two-factor');
    $world->session->set('auth_web_challenge_remember', true);

    $guard->impersonate($world->target);

    expect($guard->hasPendingChallenge())->toBeFalse()
        ->and($guard->pendingChallengeUser())->toBeNull()
        ->and($world->session->has('auth_web_challenge_name'))->toBeFalse()
        ->and($world->session->has('auth_web_challenge_remember'))->toBeFalse();
});

it(
    'refuses an invalid impersonation and changes nothing',
    function (Closure $scenario): void {
        $world = new ImpersonationWorld();
        ['guard' => $guard, 'target' => $target, 'message' => $message] = $scenario($world);
        $data = $world->session->all();
        $sessionId = $world->session->getId();
        $regenerations = $world->session->deleteOldSessionArguments;
        $dispatched = $world->events->dispatched;

        expect(fn () => $guard->impersonate($target))->toThrow(AuthException::class, $message)
            ->and($world->session->all())->toBe($data)
            ->and($world->session->getId())->toBe($sessionId)
            ->and($world->session->deleteOldSessionArguments)->toBe($regenerations)
            ->and($world->events->dispatched)->toBe($dispatched);
    },
)->with([
    'nobody logged in' => [
        fn (ImpersonationWorld $world): array => [
            'guard' => $world->guard(),
            'target' => $world->target,
            'message' => 'has no signed-in user',
        ],
    ],
    'already impersonating' => [
        function (ImpersonationWorld $world): array {
            $guard = $world->loggedInGuard();
            $guard->impersonate($world->target);

            return [
                'guard' => $guard,
                'target' => $world->other,
                'message' => 'already impersonating',
            ];
        },
    ],
    'the current user itself, with an int and a string id' => [
        fn (ImpersonationWorld $world): array => [
            'guard' => $world->loggedInGuard(),
            'target' => new VersionedUser(id: '1'),
            'message' => 'cannot impersonate the user who is signed in',
        ],
    ],
    'a target whose id the provider resolves to the current user' => [
        function (ImpersonationWorld $world): array {
            $world->provider = new ImpersonationNumericProvider([1 => $world->admin, 2 => $world->target]);

            return [
                'guard' => $world->loggedInGuard(),
                'target' => new VersionedUser(id: '01'),
                'message' => 'cannot impersonate the user who is signed in',
            ];
        },
    ],
    'a target the provider does not know' => [
        fn (ImpersonationWorld $world): array => [
            'guard' => $world->loggedInGuard(),
            'target' => new VersionedUser(id: 99),
            'message' => "does not know user '99'",
        ],
    ],
    'a target of another class with a known id' => [
        fn (ImpersonationWorld $world): array => [
            'guard' => $world->loggedInGuard(),
            'target' => new FakeAuthenticatable(id: 3),
            'message' => 'belongs to a ' . VersionedUser::class,
        ],
    ],
]);

it('impersonates the user the provider returns when it resolves the id to another spelling', function (): void {
    $world = new ImpersonationWorld();
    $world->provider = new ImpersonationNumericProvider([1 => $world->admin, 2 => $world->target, 3 => $world->other]);
    $guard = $world->loggedInGuard();

    $guard->impersonate(new VersionedUser(id: '03'));

    /** @var ImpersonationStartedEvent $event */
    $event = $world->events->dispatched[0];

    expect($world->session->get('auth_web_user_id'))->toBe(3)
        ->and($guard->user())->toBe($world->other)
        ->and($event->target)->toBe($world->other)
        ->and($world->guard()->user())->toBe($world->other);
});

it('keeps another guard of the same session out of the impersonation', function (): void {
    $world = new ImpersonationWorld();
    $world->guard('backoffice')->login($world->other);
    $guard = $world->loggedInGuard();

    $guard->impersonate($world->target);

    $backoffice = $world->guard('backoffice');

    expect($backoffice->user())->toBe($world->other)
        ->and($backoffice->isImpersonating())->toBeFalse()
        ->and($backoffice->impersonator())->toBeNull()
        ->and($world->guard()->isImpersonating())->toBeTrue();
});

it('forgets both identities on reset', function (): void {
    $world = new ImpersonationWorld();
    $guard = $world->loggedInGuard();
    $guard->impersonate($world->target);

    $guard->reset();
    $world->session->clear();

    expect($guard->user())->toBeNull()
        ->and($guard->impersonator())->toBeNull()
        ->and($guard->isImpersonating())->toBeFalse();
});

it(
    'restores the administrator when impersonation stops',
    function (string $administratorVersion, bool $sessionHasVersion): void {
        $world = new ImpersonationWorld();
        $world->admin->setSessionVersion($administratorVersion);
        $world->target->setSessionVersion('target-version');
        $guard = $world->loggedInGuard();

        if (!$sessionHasVersion) {
            $world->session->remove('auth_web_session_version');
        }

        $guard->impersonate($world->target);
        $guard->stopImpersonating();

        $nextRequest = $world->guard();

        expect($guard)->toBeInstanceOf(ImpersonationGuardInterface::class)
            ->and($guard->user())->toBe($world->admin)
            ->and($guard->impersonator())->toBeNull()
            ->and($guard->isImpersonating())->toBeFalse()
            ->and($nextRequest->user())->toBe($world->admin)
            ->and($nextRequest->id())->toBe(1)
            ->and($nextRequest->impersonator())->toBeNull()
            ->and($nextRequest->isImpersonating())->toBeFalse()
            ->and($world->session->has('auth_web_impersonator_id'))->toBeFalse()
            ->and($world->session->has('auth_web_impersonator_version'))->toBeFalse()
            ->and($world->session->has('auth_web_session_version'))->toBe($sessionHasVersion);
    },
)->with([
    'both with a session version' => ['administrator-version', true],
    'an administrator whose session holds no version' => ['', false],
]);

it('deletes the old session and starts a new session id when impersonation stops', function (): void {
    $world = new ImpersonationWorld();
    $guard = $world->loggedInGuard();
    $guard->impersonate($world->target);
    $idBefore = $world->session->getId();
    $world->session->deleteOldSessionArguments = [];

    $guard->stopImpersonating();

    expect($world->session->deleteOldSessionArguments)->toBe([true])
        ->and($world->session->getId())->not->toBe($idBefore);
});

it(
    'dispatches only the stopped event when impersonation stops',
    function (bool $deviceStorage): void {
        $world = new ImpersonationWorld($deviceStorage);
        $world->guard()->login($world->admin, remember: true);
        $guard = $world->guard();
        $guard->impersonate($world->target);
        $cookie = $world->cookies->get('remember_web');
        $adminToken = $world->admin->getRememberToken();
        $adminTokens = $world->storage->tokensFor('web', 1);
        $tokenUpdate = $world->provider->lastRememberTokenUpdate;
        $dispatchedBefore = count($world->events->dispatched);
        $seen = [];
        $world->events->beforeDispatch = function () use ($guard, &$seen): void {
            $seen = [$guard->user(), $guard->impersonator()];
        };

        $guard->stopImpersonating();

        /** @var ImpersonationStoppedEvent $event */
        $event = $world->events->dispatched[$dispatchedBefore];

        expect($world->events->dispatched)->toHaveCount($dispatchedBefore + 1)
            ->and($event)->toBeInstanceOf(ImpersonationStoppedEvent::class)
            ->and($event->impersonator)->toBe($world->admin)
            ->and($event->target)->toBe($world->target)
            ->and($event->guard)->toBe('web')
            ->and($seen)->toBe([$world->admin, null])
            ->and($cookie)->not->toBeNull()
            ->and($world->cookies->get('remember_web'))->toBe($cookie)
            ->and($world->admin->getRememberToken())->toBe($adminToken)
            ->and($world->storage->tokensFor('web', 1))->toBe($adminTokens)
            ->and($world->storage->tokensFor('web', 2))->toBeEmpty()
            ->and($world->target->getRememberToken())->toBeNull()
            ->and($world->provider->lastRememberTokenUpdate)->toBe($tokenUpdate);
    },
)->with([
    'column token' => [false],
    'device token storage' => [true],
]);

it('forgets the password confirmation before the stopped event', function (): void {
    $world = new ImpersonationWorld();
    $guard = $world->loggedInGuard();
    $guard->impersonate($world->target);
    $world->session->set(PasswordConfirmationInterface::SESSION_KEY, 1_700_000_000);
    $world->events->beforeDispatch = function (): never {
        throw new LogicException('An observer failed');
    };

    expect(fn () => $guard->stopImpersonating())->toThrow(LogicException::class, 'An observer failed')
        ->and($world->session->has(PasswordConfirmationInterface::SESSION_KEY))->toBeFalse();
});

it('stops an impersonation whose target was deleted', function (): void {
    $world = new ImpersonationWorld();
    $world->loggedInGuard()->impersonate($world->target);
    $world->provider = new FakeUserProvider([1 => $world->admin, 3 => $world->other]);
    $guard = $world->guard();
    $dispatchedBefore = count($world->events->dispatched);

    $guard->stopImpersonating();

    /** @var ImpersonationStoppedEvent $event */
    $event = $world->events->dispatched[$dispatchedBefore];

    expect($event)->toBeInstanceOf(ImpersonationStoppedEvent::class)
        ->and($event->impersonator)->toBe($world->admin)
        ->and($event->target)->toBeNull()
        ->and($guard->user())->toBe($world->admin)
        ->and($guard->isImpersonating())->toBeFalse()
        ->and($world->guard()->user())->toBe($world->admin);
});

it(
    'refuses to stop without an impersonation',
    function (bool $loggedIn): void {
        $world = new ImpersonationWorld();
        $guard = $loggedIn ? $world->loggedInGuard() : $world->guard();
        $data = $world->session->all();
        $sessionId = $world->session->getId();
        $regenerations = $world->session->deleteOldSessionArguments;
        $dispatched = $world->events->dispatched;

        expect(fn () => $guard->stopImpersonating())->toThrow(AuthException::class, 'is not impersonating')
            ->and($world->session->all())->toBe($data)
            ->and($world->session->getId())->toBe($sessionId)
            ->and($world->session->deleteOldSessionArguments)->toBe($regenerations)
            ->and($world->events->dispatched)->toBe($dispatched);
    },
)->with([
    'signed in' => [true],
    'nobody signed in' => [false],
]);

it(
    'ends both identities when the administrator\'s session version changed',
    function (bool $targetExists): void {
        $world = new ImpersonationWorld();
        $world->admin->setSessionVersion('administrator-version');
        $world->target->setSessionVersion('target-version');
        $world->loggedInGuard()->impersonate($world->target);
        $world->admin->setSessionVersion('signed-out-everywhere');

        if (!$targetExists) {
            $world->provider = new FakeUserProvider([1 => $world->admin, 3 => $world->other]);
        }

        $guard = $world->guard();
        $dispatched = $world->events->dispatched;

        expect($guard->user())->toBeNull()
            ->and($world->session->has('auth_web_user_id'))->toBeFalse()
            ->and($world->session->has('auth_web_session_version'))->toBeFalse()
            ->and($world->session->has('auth_web_impersonator_id'))->toBeFalse()
            ->and($world->session->has('auth_web_impersonator_version'))->toBeFalse()
            ->and($world->events->dispatched)->toBe($dispatched)
            ->and(fn () => $guard->stopImpersonating())->toThrow(AuthException::class, 'is not impersonating')
            ->and($world->guard()->user())->toBeNull()
            ->and($world->guard()->isImpersonating())->toBeFalse();
    },
)->with([
    'the target exists' => [true],
    'the target was deleted' => [false],
]);

it(
    'does not return an administrator whose session is no longer valid',
    function (Closure $firstCall): void {
        $world = new ImpersonationWorld();
        $world->admin->setSessionVersion('administrator-version');
        $world->target->setSessionVersion('target-version');
        $world->loggedInGuard()->impersonate($world->target);
        $world->admin->setSessionVersion('signed-out-everywhere');
        $guard = $world->guard();

        expect($firstCall($guard))->toBeFalse()
            ->and($guard->user())->toBeNull()
            ->and($guard->impersonator())->toBeNull()
            ->and($guard->isImpersonating())->toBeFalse()
            ->and($world->session->has('auth_web_impersonator_id'))->toBeFalse();
    },
)->with([
    'impersonator()' => [fn (SessionGuard $guard): bool => $guard->impersonator() !== null],
    'isImpersonating()' => [fn (SessionGuard $guard): bool => $guard->isImpersonating()],
    'stopImpersonating()' => [
        function (SessionGuard $guard): bool {
            try {
                $guard->stopImpersonating();
            } catch (AuthException) {
                return false;
            }

            return true;
        },
    ],
]);

it('goes on impersonating when the target was deleted', function (): void {
    $world = new ImpersonationWorld();
    $world->loggedInGuard()->impersonate($world->target);
    $world->provider = new FakeUserProvider([1 => $world->admin, 3 => $world->other]);
    $guard = $world->guard();

    expect($guard->user())->toBeNull()
        ->and($guard->isImpersonating())->toBeTrue()
        ->and($guard->impersonator())->toBe($world->admin)
        ->and($world->guard()->isImpersonating())->toBeTrue();
});

it('ends both identities when the administrator was deleted', function (): void {
    $world = new ImpersonationWorld();
    $world->loggedInGuard()->impersonate($world->target);
    $world->provider = new FakeUserProvider([2 => $world->target, 3 => $world->other]);
    $guard = $world->guard();
    $dispatched = $world->events->dispatched;

    expect($guard->user())->toBeNull()
        ->and($guard->isImpersonating())->toBeFalse()
        ->and($world->session->has('auth_web_user_id'))->toBeFalse()
        ->and($world->session->has('auth_web_impersonator_id'))->toBeFalse()
        ->and($world->events->dispatched)->toBe($dispatched)
        ->and(fn () => $guard->stopImpersonating())->toThrow(AuthException::class, 'is not impersonating')
        ->and($world->guard()->user())->toBeNull();
});

it(
    'ends both identities when the target\'s session version changed',
    function (bool $withRememberCookie): void {
        $world = new ImpersonationWorld();
        $world->admin->setSessionVersion('administrator-version');
        $world->target->setSessionVersion('target-version');

        if ($withRememberCookie) {
            $world->guard()->login($world->admin, remember: true);
        } else {
            $world->guard()->login($world->admin);
        }

        $world->guard()->impersonate($world->target);
        $world->target->setSessionVersion('signed-out-everywhere');

        $expectedUser = $withRememberCookie ? $world->admin : null;
        $nextRequest = $world->guard();

        expect($nextRequest->user())->toBe($expectedUser)
            ->and($nextRequest->isImpersonating())->toBeFalse()
            ->and($nextRequest->impersonator())->toBeNull()
            ->and($world->session->has('auth_web_impersonator_id'))->toBeFalse()
            ->and($world->session->has('auth_web_impersonator_version'))->toBeFalse();

        $thirdRequest = $world->guard();

        expect($thirdRequest->user())->toBe($expectedUser)
            ->and($thirdRequest->isImpersonating())->toBeFalse()
            ->and($thirdRequest->impersonator())->toBeNull();
    },
)->with([
    'without a remember cookie' => [false],
    'with the administrator\'s remember cookie' => [true],
]);

it(
    'keeps the administrator\'s session version of the login, not the current one',
    function (bool $changesBeforeStop): void {
        $world = new ImpersonationWorld();
        $world->admin->setSessionVersion('administrator-version');
        $world->target->setSessionVersion('target-version');
        $guard = $world->loggedInGuard();
        $guard->user();

        if ($changesBeforeStop) {
            $guard->impersonate($world->target);
            $guard->user();
            $world->admin->setSessionVersion('signed-out-everywhere');
            $guard->stopImpersonating();
        } else {
            $world->admin->setSessionVersion('signed-out-everywhere');
            $guard->impersonate($world->target);
        }

        $nextRequest = $world->guard();

        expect($nextRequest->user())->toBeNull()
            ->and($nextRequest->isImpersonating())->toBeFalse()
            ->and($world->session->has('auth_web_user_id'))->toBeFalse();
    },
)->with([
    'it changes before impersonate()' => [false],
    'it changes before stopImpersonating()' => [true],
]);

it(
    'throws an AuthException for starting or stopping outside a request',
    function (Closure $call): void {
        $world = new ImpersonationWorld();
        $outsideRequest = new SessionGuard(
            session: new Session(
                $this->createStub(SessionHandlerInterface::class),
                new SessionConfig(new FakeConfigRepository()),
            ),
            provider: $world->provider,
            name: 'web',
        );

        try {
            $outsideRequest->user();
        } catch (AuthException $expected) {
            // The message impersonate() and stopImpersonating() have to repeat
        }

        expect(fn () => $call($outsideRequest, $world))->toThrow(AuthException::class, $expected->getMessage());
    },
)->with([
    'impersonate()' => [fn (SessionGuard $guard, ImpersonationWorld $world) => $guard->impersonate($world->target)],
    'stopImpersonating()' => [fn (SessionGuard $guard) => $guard->stopImpersonating()],
]);

it('reads the administrator and the target from the primary database', function (): void {
    $scope = new RecordingPrimaryReadScope();
    $administrator = new VersionedUser(id: 1);
    $target = new VersionedUser(id: 2);
    $session = new FakeSession();
    $session->start();
    $newRequest = fn (): SessionGuard => new SessionGuard(
        session: $session,
        provider: new ScopeObservingUserProvider($scope, [1 => $administrator, 2 => $target]),
        name: 'web',
        primaryReadScope: $scope,
    );
    $newRequest()->login($administrator);
    $reads = function (callable $call) use ($scope): array {
        $scope->observed = [];
        $call();

        return $scope->observed;
    };

    expect($reads(fn () => $newRequest()->impersonate($target)))->toBe(
        ['retrieveById@primary', 'retrieveById@primary'],
    )
        ->and($reads(fn () => $newRequest()->user()))->toBe(['retrieveById@primary', 'retrieveById@primary'])
        ->and($reads(fn () => $newRequest()->stopImpersonating()))->toBe(
            ['retrieveById@primary', 'retrieveById@primary'],
        );
});

it('cancels a pending login challenge when impersonation stops', function (): void {
    $world = new ImpersonationWorld();
    $guard = $world->loggedInGuard();
    $guard->impersonate($world->target);
    $world->session->set('auth_web_challenge_user_id', 3);
    $world->session->set('auth_web_challenge_name', 'two-factor');
    $world->session->set('auth_web_challenge_remember', true);

    $guard->stopImpersonating();

    expect($guard->hasPendingChallenge())->toBeFalse()
        ->and($guard->pendingChallengeUser())->toBeNull()
        ->and($world->session->has('auth_web_challenge_name'))->toBeFalse()
        ->and($world->session->has('auth_web_challenge_remember'))->toBeFalse();
});
