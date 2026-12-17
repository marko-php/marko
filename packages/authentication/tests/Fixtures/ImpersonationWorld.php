<?php

declare(strict_types=1);

namespace Marko\Authentication\Tests\Fixtures;

use Marko\Authentication\Config\AuthConfig;
use Marko\Authentication\Contracts\LoginChallengeInterface;
use Marko\Authentication\Contracts\UserPersisterInterface;
use Marko\Authentication\Guard\SessionGuard;
use Marko\Authentication\Token\RememberTokenManager;
use Marko\Authentication\UserPersisterResolver;
use Marko\Core\Container\Container;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeCookieJar;
use Marko\Testing\Fake\FakeUserPersister;
use Marko\Testing\Fake\FakeUserProvider;

/**
 * An administrator (id 1) and a target (id 2) on one session. guard() builds the guard
 * of the next request on that same session.
 */
class ImpersonationWorld
{
    public readonly ImpersonationRecordingSession $session;

    public readonly VersionedUser $admin;

    public readonly VersionedUser $target;

    public readonly VersionedUser $other;

    public FakeUserProvider $provider;

    public ImpersonationEventDispatcher $events;

    public readonly FakeCookieJar $cookies;

    public readonly RememberTokenManager $tokenManager;

    public readonly InMemoryRememberTokenStorage $storage;

    public readonly FakeUserPersister $persister;

    /** @var list<LoginChallengeInterface> */
    public array $challenges = [];

    public function __construct(
        public readonly bool $deviceStorage = false,
    ) {
        $clock = new FakeClock('2026-01-01 12:00:00');
        $this->tokenManager = new RememberTokenManager($clock);
        $this->storage = new InMemoryRememberTokenStorage($clock);
        $this->session = new ImpersonationRecordingSession();
        $this->session->start();
        $this->admin = new VersionedUser(id: 1);
        $this->target = new VersionedUser(id: 2);
        $this->other = new VersionedUser(id: 3);
        $this->provider = new FakeUserProvider([1 => $this->admin, 2 => $this->target, 3 => $this->other]);
        $this->events = new ImpersonationEventDispatcher();
        $this->cookies = new FakeCookieJar();
        $this->persister = new FakeUserPersister();
    }

    public function guard(
        string $name = 'web',
    ): SessionGuard {
        $container = new Container();
        $container->instance(UserPersisterInterface::class, $this->persister);

        return new SessionGuard(
            session: $this->session,
            provider: $this->provider,
            name: $name,
            cookieJar: $this->cookies,
            tokenManager: $this->tokenManager,
            eventDispatcher: $this->events,
            rememberTokenStorage: $this->deviceStorage ? $this->storage : null,
            userPersisterResolver: new UserPersisterResolver(new AuthConfig(new FakeConfigRepository()), $container),
            challenges: $this->challenges,
        );
    }

    /**
     * The administrator logged in, ready to impersonate. The events of the login are forgotten.
     */
    public function loggedInGuard(): SessionGuard
    {
        $guard = $this->guard();
        $guard->login($this->admin);
        $this->events = new ImpersonationEventDispatcher();

        return $this->guard();
    }
}
