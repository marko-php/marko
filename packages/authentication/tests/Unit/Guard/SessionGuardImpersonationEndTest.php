<?php

declare(strict_types=1);

namespace Marko\Authentication\Tests\Unit\Guard;

use Closure;
use DateTimeImmutable;
use Marko\Authentication\AuthenticatableInterface;
use Marko\Authentication\Contracts\LoginChallengeInterface;
use Marko\Authentication\Event\FailedLoginEvent;
use Marko\Authentication\Event\ImpersonationStoppedEvent;
use Marko\Authentication\Event\LoginEvent;
use Marko\Authentication\Event\LogoutEvent;
use Marko\Authentication\Exceptions\AuthException;
use Marko\Authentication\Tests\Fixtures\ImpersonationWorld;
use Marko\Authentication\Token\RememberTokenRecord;
use Marko\Testing\Fake\FakeUserProvider;

it(
    'ends the impersonation when a user logs in',
    function (Closure $loggedInUser, bool $onTheSameGuard): void {
        $world = new ImpersonationWorld();
        $guard = $world->loggedInGuard();
        $guard->impersonate($world->target);
        $user = $loggedInUser($world);
        $loginGuard = $onTheSameGuard ? $guard : $world->guard();
        $dispatchedBefore = count($world->events->dispatched);
        $seen = [];
        $world->events->beforeDispatch = function () use ($loginGuard, &$seen): void {
            $seen[] = [$loginGuard->user(), $loginGuard->impersonator()];
        };

        $loginGuard->login($user);

        /** @var array{ImpersonationStoppedEvent, LoginEvent} $dispatched */
        $dispatched = array_slice($world->events->dispatched, $dispatchedBefore);
        $nextRequest = $world->guard();

        expect($loginGuard->user())->toBe($user)
            ->and($loginGuard->impersonator())->toBeNull()
            ->and($loginGuard->isImpersonating())->toBeFalse()
            ->and($nextRequest->user())->toBe($user)
            ->and($nextRequest->impersonator())->toBeNull()
            ->and($nextRequest->isImpersonating())->toBeFalse()
            ->and($world->session->has('auth_web_impersonator_id'))->toBeFalse()
            ->and($world->session->has('auth_web_impersonator_version'))->toBeFalse()
            ->and(fn () => $nextRequest->stopImpersonating())->toThrow(AuthException::class, 'is not impersonating')
            ->and($dispatched)->toHaveCount(2)
            ->and($dispatched[0])->toBeInstanceOf(ImpersonationStoppedEvent::class)
            ->and($dispatched[0]->impersonator)->toBe($world->admin)
            ->and($dispatched[0]->target)->toBe($world->target)
            ->and($dispatched[0]->guard)->toBe('web')
            ->and($dispatched[1])->toBeInstanceOf(LoginEvent::class)
            ->and($dispatched[1]->user)->toBe($user)
            ->and($seen)->toBe([[$user, null], [$user, null]]);
    },
)->with([
    'a third user' => [fn (ImpersonationWorld $world) => $world->other, false],
    'the target' => [fn (ImpersonationWorld $world) => $world->target, false],
    'the administrator' => [fn (ImpersonationWorld $world) => $world->admin, false],
    'a third user on the guard that impersonated' => [fn (ImpersonationWorld $world) => $world->other, true],
    'the target on the guard that impersonated' => [fn (ImpersonationWorld $world) => $world->target, true],
    'the administrator on the guard that impersonated' => [fn (ImpersonationWorld $world) => $world->admin, true],
]);

it(
    'does not log the administrator in by remember cookie during another user\'s login',
    function (bool $deviceStorage): void {
        $world = new ImpersonationWorld($deviceStorage);
        $world->target->setSessionVersion('target-version');
        $world->guard()->login($world->admin, remember: true);
        $world->guard()->impersonate($world->target);
        $world->target->setSessionVersion('signed-out-everywhere');
        $cookie = $world->cookies->get('remember_web');
        $adminToken = $world->admin->getRememberToken();
        $adminTokens = $world->storage->tokensFor('web', 1);
        $dispatchedBefore = count($world->events->dispatched);

        $world->guard()->login($world->other);

        /** @var list<LoginEvent> $loginEvents */
        $loginEvents = array_values(array_filter(
            array_slice($world->events->dispatched, $dispatchedBefore),
            fn (object $event): bool => $event instanceof LoginEvent,
        ));

        expect($loginEvents)->toHaveCount(1)
            ->and($loginEvents[0]->user)->toBe($world->other)
            ->and($cookie)->not->toBeNull()
            ->and($world->cookies->get('remember_web'))->toBe($cookie)
            ->and($world->admin->getRememberToken())->toBe($adminToken)
            ->and($world->storage->tokensFor('web', 1))->toBe($adminTokens)
            ->and($world->guard()->user())->toBe($world->other);
    },
)->with([
    'column token' => [false],
    'device token storage' => [true],
]);

/**
 * A challenge every login has to pass.
 */
function impersonationChallenge(): LoginChallengeInterface
{
    return new readonly class () implements LoginChallengeInterface
    {
        public function requiresChallenge(
            AuthenticatableInterface $user,
        ): bool {
            return true;
        }

        public function getName(): string
        {
            return 'two-factor';
        }
    };
}

it('ends the impersonation when a login has to pass a challenge', function (): void {
    $world = new ImpersonationWorld();
    $world->loggedInGuard()->impersonate($world->target);
    $world->challenges = [impersonationChallenge()];
    $guard = $world->guard();
    $dispatchedBefore = count($world->events->dispatched);
    $seen = [];
    $world->events->beforeDispatch = function () use ($guard, &$seen): void {
        $seen[] = [$guard->user(), $guard->impersonator(), $guard->pendingChallengeUser()];
    };

    $loggedIn = $guard->attempt(['identifier' => 3]);

    /** @var array{ImpersonationStoppedEvent} $dispatched */
    $dispatched = array_slice($world->events->dispatched, $dispatchedBefore);

    expect($loggedIn)->toBeFalse()
        ->and($guard->user())->toBeNull()
        ->and($guard->impersonator())->toBeNull()
        ->and($guard->isImpersonating())->toBeFalse()
        ->and($guard->pendingChallengeUser())->toBe($world->other)
        ->and($world->session->has('auth_web_impersonator_id'))->toBeFalse()
        ->and($world->session->has('auth_web_impersonator_version'))->toBeFalse()
        ->and($dispatched)->toHaveCount(1)
        ->and($dispatched[0])->toBeInstanceOf(ImpersonationStoppedEvent::class)
        ->and($dispatched[0]->impersonator)->toBe($world->admin)
        ->and($dispatched[0]->target)->toBe($world->target)
        ->and($seen)->toBe([[null, null, $world->other]]);

    $nextRequest = $world->guard();
    $nextRequest->completeChallenge();

    expect($nextRequest->user())->toBe($world->other)
        ->and($nextRequest->isImpersonating())->toBeFalse()
        ->and($world->guard()->impersonator())->toBeNull()
        ->and($world->session->has('auth_web_impersonator_id'))->toBeFalse()
        ->and(array_slice($world->events->dispatched, $dispatchedBefore + 1))->toHaveCount(1)
        ->and($world->events->dispatched[$dispatchedBefore + 1])->toBeInstanceOf(LoginEvent::class);
});

it(
    'continues the impersonation after a failed login attempt',
    function (Closure $failingProvider): void {
        $world = new ImpersonationWorld();
        $world->loggedInGuard()->impersonate($world->target);
        $provider = $world->provider;
        $world->provider = $failingProvider($world);
        $dispatchedBefore = count($world->events->dispatched);

        $loggedIn = $world->guard()->attempt(['identifier' => 3]);

        $dispatched = array_slice($world->events->dispatched, $dispatchedBefore);
        $world->provider = $provider;
        $nextRequest = $world->guard();

        expect($loggedIn)->toBeFalse()
            ->and($dispatched)->toHaveCount(1)
            ->and($dispatched[0])->toBeInstanceOf(FailedLoginEvent::class)
            ->and($nextRequest->user())->toBe($world->target)
            ->and($nextRequest->impersonator())->toBe($world->admin)
            ->and($nextRequest->isImpersonating())->toBeTrue();
    },
)->with([
    'a wrong password' => [fn (ImpersonationWorld $world) => new FakeUserProvider(
        [3 => $world->other],
        fn (): bool => false,
    )],
    'an unknown user' => [fn () => new FakeUserProvider()],
]);

it(
    'ends both identities on logout',
    function (bool $deviceStorage): void {
        $world = new ImpersonationWorld($deviceStorage);
        $world->guard()->login($world->admin, remember: true);
        $guard = $world->guard();
        $guard->impersonate($world->target);
        $cookie = $world->cookies->get('remember_web');

        $guard->logout();

        $world->cookies->set('remember_web', $cookie);
        $nextRequest = $world->guard();

        expect($cookie)->not->toBeNull()
            ->and($guard->user())->toBeNull()
            ->and($guard->isImpersonating())->toBeFalse()
            ->and($world->session->has('auth_web_user_id'))->toBeFalse()
            ->and($world->session->has('auth_web_impersonator_id'))->toBeFalse()
            ->and($world->session->has('auth_web_impersonator_version'))->toBeFalse()
            ->and($nextRequest->user())->toBeNull()
            ->and($nextRequest->guest())->toBeTrue()
            ->and($nextRequest->isImpersonating())->toBeFalse()
            ->and($nextRequest->impersonator())->toBeNull();
    },
)->with([
    'column token' => [false],
    'device token storage' => [true],
]);

it(
    'revokes only the administrator\'s remember token on logout',
    function (bool $deviceStorage): void {
        $world = new ImpersonationWorld($deviceStorage);
        $expiresAt = new DateTimeImmutable('2026-02-01 12:00:00');
        $world->target->setRememberToken('target-column-token');
        $world->target->setRememberTokenExpiresAt($expiresAt);
        $world->storage->store(new RememberTokenRecord(
            guard: 'web',
            userId: 2,
            selector: 'target-selector',
            validatorHash: 'target-validator-hash',
            expiresAt: $expiresAt,
        ));
        $targetTokens = $world->storage->tokensFor('web', 2);
        $world->guard()->login($world->admin, remember: true);
        $guard = $world->guard();
        $guard->impersonate($world->target);

        $guard->logout();

        expect($targetTokens)->toHaveCount(1)
            ->and($world->target->getRememberToken())->toBe('target-column-token')
            ->and($world->target->getRememberTokenExpiresAt())->toBe($expiresAt)
            ->and($world->storage->tokensFor('web', 2))->toBe($targetTokens)
            ->and($world->cookies->get('remember_web'))->toBeNull()
            ->and($world->admin->getRememberToken())->toBeNull()
            ->and($world->storage->tokensFor('web', 1))->toBeEmpty();
    },
)->with([
    'column token' => [false],
    'device token storage' => [true],
]);

it('dispatches the stopped event and a logout event for the administrator on logout', function (): void {
    $world = new ImpersonationWorld();
    $world->guard()->login($world->admin, remember: true);
    $guard = $world->guard();
    $guard->impersonate($world->target);
    $dispatchedBefore = count($world->events->dispatched);
    $seen = [];
    $world->events->beforeDispatch = function () use ($guard, &$seen): void {
        $seen[] = [$guard->user(), $guard->impersonator()];
    };

    $guard->logout();

    /** @var array{ImpersonationStoppedEvent, LogoutEvent} $dispatched */
    $dispatched = array_slice($world->events->dispatched, $dispatchedBefore);

    expect($dispatched)->toHaveCount(2)
        ->and($dispatched[0])->toBeInstanceOf(ImpersonationStoppedEvent::class)
        ->and($dispatched[0]->impersonator)->toBe($world->admin)
        ->and($dispatched[0]->target)->toBe($world->target)
        ->and($dispatched[0]->guard)->toBe('web')
        ->and($dispatched[1])->toBeInstanceOf(LogoutEvent::class)
        ->and($dispatched[1]->user)->toBe($world->admin)
        ->and($seen)->toBe([[null, null], [null, null]]);
});

it(
    'logs out when the target was deleted',
    function (bool $deviceStorage): void {
        $world = new ImpersonationWorld($deviceStorage);
        $world->guard()->login($world->admin, remember: true);
        $world->guard()->impersonate($world->target);
        $world->provider = new FakeUserProvider([1 => $world->admin, 3 => $world->other]);
        $guard = $world->guard();
        $cookie = $world->cookies->get('remember_web');
        $idBefore = $world->session->getId();
        $world->session->deleteOldSessionArguments = [];
        $dispatchedBefore = count($world->events->dispatched);

        $guard->logout();

        /** @var array{ImpersonationStoppedEvent, LogoutEvent} $dispatched */
        $dispatched = array_slice($world->events->dispatched, $dispatchedBefore);
        $world->cookies->set('remember_web', $cookie);
        $nextRequest = $world->guard();

        expect($world->session->deleteOldSessionArguments)->toBe([true])
            ->and($world->session->getId())->not->toBe($idBefore)
            ->and($dispatched)->toHaveCount(2)
            ->and($dispatched[0])->toBeInstanceOf(ImpersonationStoppedEvent::class)
            ->and($dispatched[0]->impersonator)->toBe($world->admin)
            ->and($dispatched[0]->target)->toBeNull()
            ->and($dispatched[1])->toBeInstanceOf(LogoutEvent::class)
            ->and($dispatched[1]->user)->toBe($world->admin)
            ->and($world->admin->getRememberToken())->toBeNull()
            ->and($world->storage->tokensFor('web', 1))->toBeEmpty()
            ->and($world->session->has('auth_web_user_id'))->toBeFalse()
            ->and($world->session->has('auth_web_impersonator_id'))->toBeFalse()
            ->and($nextRequest->user())->toBeNull()
            ->and($nextRequest->isImpersonating())->toBeFalse();
    },
)->with([
    'column token' => [false],
    'device token storage' => [true],
]);

it(
    'keeps the current session when other devices of the administrator are logged out while impersonating',
    function (): void {
        $world = new ImpersonationWorld();
        $world->admin->setSessionVersion('administrator-version');
        $world->target->setSessionVersion('target-version');
        $guard = $world->loggedInGuard();
        $guard->impersonate($world->target);

        $guard->logoutOtherDevices($world->admin);

        $nextRequest = $world->guard();

        expect($world->admin->getSessionVersion())->not->toBe('administrator-version')
            ->and($nextRequest->user())->toBe($world->target)
            ->and($nextRequest->impersonator())->toBe($world->admin);

        $nextRequest->stopImpersonating();

        expect($world->guard()->user())->toBe($world->admin)
            ->and($world->guard()->isImpersonating())->toBeFalse();
    },
);

it('keeps the impersonation when other devices of the target are logged out', function (): void {
    $world = new ImpersonationWorld();
    $world->admin->setSessionVersion('administrator-version');
    $world->target->setSessionVersion('target-version');
    $guard = $world->loggedInGuard();
    $guard->impersonate($world->target);

    $guard->logoutOtherDevices($world->target);

    $nextRequest = $world->guard();

    expect($world->target->getSessionVersion())->not->toBe('target-version')
        ->and($nextRequest->user())->toBe($world->target)
        ->and($nextRequest->impersonator())->toBe($world->admin)
        ->and($world->guard()->isImpersonating())->toBeTrue();
});
