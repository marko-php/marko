<?php

declare(strict_types=1);

namespace Marko\Authentication\Tests\Unit\Guard;

use Marko\Authentication\Event\LoginEvent;
use Marko\Authentication\Guard\SessionGuard;
use Marko\Authentication\Tests\Fixtures\RecordingPrimaryReadScope;
use Marko\Authentication\Tests\Fixtures\ScopeObservingRememberTokenStorage;
use Marko\Authentication\Tests\Fixtures\ScopeObservingUserProvider;
use Marko\Authentication\Token\RememberTokenManager;
use Marko\Authentication\Token\RememberTokenRecord;
use Marko\Core\Event\Event;
use Marko\Core\Event\EventDispatcherInterface;
use Marko\Testing\Fake\FakeAuthenticatable;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeCookieJar;
use Marko\Testing\Fake\FakeSession;

/**
 * Records, per dispatched event, whether the primary read scope was active at that moment.
 */
readonly class ScopeObservingEventDispatcher implements EventDispatcherInterface
{
    public function __construct(
        private RecordingPrimaryReadScope $scope,
    ) {}

    public function dispatch(
        Event $event,
    ): void {
        $this->scope->observe($event::class);
    }
}

describe('SessionGuard primary reads', function (): void {
    it('loads the session user inside the primary read scope', function (int $sessionUserId, bool $userExists): void {
        $scope = new RecordingPrimaryReadScope();
        $user = new FakeAuthenticatable(id: 42);
        $session = new FakeSession();
        $session->start();
        $session->set('auth_web_user_id', $sessionUserId);
        $guard = new SessionGuard(
            session: $session,
            provider: new ScopeObservingUserProvider($scope, [42 => $user]),
            name: 'web',
            primaryReadScope: $scope,
        );

        expect($guard->user())->toBe($userExists ? $user : null)
            ->and($scope->observed)->toBe(['retrieveById@primary'])
            ->and($scope->calls)->toBe(1);
    })->with([
        'the user exists' => [42, true],
        'the user is missing' => [99, false],
    ]);

    it('reads the remember token user inside the primary read scope', function (): void {
        $scope = new RecordingPrimaryReadScope();
        $tokenManager = new RememberTokenManager(new FakeClock());
        $user = new FakeAuthenticatable(id: 42);
        $user->setRememberToken($tokenManager->hash('plain-token'));
        $user->setRememberTokenExpiresAt($tokenManager->expiresAt());
        $cookieJar = new FakeCookieJar();
        $cookieJar->set('remember_web', '42|plain-token');
        $session = new FakeSession();
        $session->start();
        $guard = new SessionGuard(
            session: $session,
            provider: new ScopeObservingUserProvider($scope, [42 => $user]),
            name: 'web',
            cookieJar: $cookieJar,
            tokenManager: $tokenManager,
            eventDispatcher: new ScopeObservingEventDispatcher($scope),
            primaryReadScope: $scope,
        );

        expect($guard->user())->toBe($user)
            ->and($scope->observed)->toBe([
                'retrieveByRememberToken@primary',
                LoginEvent::class . '@outside',
            ])
            ->and($scope->calls)->toBe(1);
    });

    it('reads the device remember token and its user inside the primary read scope', function (): void {
        $scope = new RecordingPrimaryReadScope();
        $clock = new FakeClock();
        $tokenManager = new RememberTokenManager($clock);
        $user = new FakeAuthenticatable(id: 42);
        $storage = new ScopeObservingRememberTokenStorage($clock, $scope);
        $storage->store(new RememberTokenRecord(
            guard: 'web',
            userId: 42,
            selector: 'selector',
            validatorHash: $tokenManager->hash('validator'),
            expiresAt: $tokenManager->expiresAt(),
        ));
        $cookieJar = new FakeCookieJar();
        $cookieJar->set('remember_web', 'selector:validator');
        $session = new FakeSession();
        $session->start();
        $guard = new SessionGuard(
            session: $session,
            provider: new ScopeObservingUserProvider($scope, [42 => $user]),
            name: 'web',
            cookieJar: $cookieJar,
            tokenManager: $tokenManager,
            eventDispatcher: new ScopeObservingEventDispatcher($scope),
            rememberTokenStorage: $storage,
            primaryReadScope: $scope,
        );

        expect($guard->user())->toBe($user)
            ->and($scope->observed)->toBe([
                'findBySelector@primary',
                'retrieveById@primary',
                'rotateValidator@outside',
                LoginEvent::class . '@outside',
            ]);
    });

    it('loads the pending challenge user inside the primary read scope', function (): void {
        $scope = new RecordingPrimaryReadScope();
        $user = new FakeAuthenticatable(id: 42);
        $session = new FakeSession();
        $session->start();
        $session->set('auth_web_challenge_user_id', 42);
        $guard = new SessionGuard(
            session: $session,
            provider: new ScopeObservingUserProvider($scope, [42 => $user]),
            name: 'web',
            primaryReadScope: $scope,
        );

        expect($guard->pendingChallengeUser())->toBe($user)
            ->and($scope->observed)->toBe(['retrieveById@primary']);
    });
});
