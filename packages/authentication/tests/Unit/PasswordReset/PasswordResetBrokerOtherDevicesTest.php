<?php

declare(strict_types=1);

namespace Marko\Authentication\Tests\Unit\PasswordReset;

use Marko\Authentication\AuthenticatableInterface;
use Marko\Authentication\AuthManager;
use Marko\Authentication\Config\AuthConfig;
use Marko\Authentication\Contracts\GuardInterface;
use Marko\Authentication\Contracts\OtherDeviceLogoutInterface;
use Marko\Authentication\Contracts\UserPersisterInterface;
use Marko\Authentication\Contracts\UserProviderInterface;
use Marko\Authentication\Guard\GuardDriverRegistry;
use Marko\Authentication\Guard\SessionGuard;
use Marko\Authentication\Hashing\BcryptPasswordHasher;
use Marko\Authentication\PasswordReset\PasswordResetBroker;
use Marko\Authentication\PasswordReset\ResetStatus;
use Marko\Authentication\Tests\Fixtures\InMemoryPasswordResetTokenRepository;
use Marko\Authentication\Tests\Fixtures\InMemoryRememberTokenStorage;
use Marko\Authentication\Tests\Fixtures\RecordingResetLinkNotifier;
use Marko\Authentication\Tests\Fixtures\VersionedResettableUser;
use Marko\Authentication\Token\RememberTokenManager;
use Marko\Authentication\UserPersisterResolver;
use Marko\Authentication\UserProviderResolver;
use Marko\Core\Container\Container;
use Marko\RateLimiter\RateLimiter;
use Marko\Testing\Fake\FakeCache;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeCookieJar;
use Marko\Testing\Fake\FakeEventDispatcher;
use Marko\Testing\Fake\FakeGuard;
use Marko\Testing\Fake\FakeSession;
use Marko\Testing\Fake\FakeUserPersister;
use Marko\Testing\Fake\FakeUserProvider;

/**
 * A user provider that finds the one user by its email and by its id, as a real provider does.
 */
class ResetSessionsProvider extends FakeUserProvider
{
    public function __construct(
        private readonly VersionedResettableUser $user,
    ) {
        parent::__construct([$user->getAuthIdentifier() => $user]);
    }

    public function retrieveByCredentials(
        array $credentials,
    ): ?VersionedResettableUser {
        return ($credentials['email'] ?? null) === $this->user->getEmailForPasswordReset() ? $this->user : null;
    }
}

/**
 * A guard that records the users whose other devices it was asked to log out.
 */
class RecordingOtherDeviceGuard extends FakeGuard implements OtherDeviceLogoutInterface
{
    /** @var list<AuthenticatableInterface> */
    public array $loggedOut = [];

    public function logoutOtherDevices(
        AuthenticatableInterface $user,
    ): void {
        $this->loggedOut[] = $user;
    }
}

/**
 * A broker wired to an AuthManager, plus the browsers (a session each) of the user whose sessions a reset ends.
 */
class ResetSessionsWorld
{
    public FakeClock $clock;

    public InMemoryPasswordResetTokenRepository $tokens;

    public RecordingResetLinkNotifier $notifier;

    public InMemoryRememberTokenStorage $rememberTokens;

    public FakeUserPersister $persister;

    public FakeEventDispatcher $events;

    public VersionedResettableUser $user;

    public ResetSessionsProvider $provider;

    public Container $container;

    public AuthConfig $authConfig;

    public AuthManager $authManager;

    /**
     * @param array<string, array<string, mixed>> $guards
     */
    public function __construct(
        array $guards = ['web' => ['driver' => 'session', 'provider' => 'users']],
        GuardDriverRegistry $guardDriverRegistry = new GuardDriverRegistry(),
    ) {
        $this->clock = new FakeClock('2026-06-01 12:00:00');
        $this->tokens = new InMemoryPasswordResetTokenRepository();
        $this->notifier = new RecordingResetLinkNotifier();
        $this->rememberTokens = new InMemoryRememberTokenStorage($this->clock);
        $this->persister = new FakeUserPersister();
        $this->events = new FakeEventDispatcher();
        $this->user = new VersionedResettableUser(7, 'ada@example.com');
        $this->provider = new ResetSessionsProvider($this->user);
        $this->container = new Container();
        $this->container->instance(UserProviderInterface::class, $this->provider);
        $this->container->instance(UserPersisterInterface::class, $this->persister);
        $this->authConfig = new AuthConfig(new FakeConfigRepository([
            'authentication.default.guard' => array_key_first($guards),
            'authentication.guards' => $guards,
            'authentication.remember.cookie.prefix' => 'remember_',
            'authentication.password_reset.provider' => 'users',
            'authentication.password_reset.expire_seconds' => 3600,
            'authentication.password_reset.throttle_seconds' => 60,
        ]));
        $session = new FakeSession();
        $session->start();
        $this->authManager = new AuthManager(
            $this->authConfig,
            $session,
            new UserProviderResolver($this->authConfig, $this->container),
            $this->events,
            new FakeCookieJar(),
            new RememberTokenManager($this->clock),
            $this->container,
            $guardDriverRegistry,
            rememberTokenStorage: $this->rememberTokens,
            userPersisterResolver: new UserPersisterResolver($this->authConfig, $this->container),
        );
    }

    /**
     * @return array{session: FakeSession, cookies: FakeCookieJar}
     */
    public function browser(): array
    {
        $session = new FakeSession();
        $session->start();

        return ['session' => $session, 'cookies' => new FakeCookieJar()];
    }

    /**
     * The guard of a fresh request from one browser, as the session guard of the 'web' guard builds it.
     *
     * @param array{session: FakeSession, cookies: FakeCookieJar} $browser
     */
    public function guardFor(
        array $browser,
    ): SessionGuard {
        return new SessionGuard(
            $browser['session'],
            $this->provider,
            'web',
            $browser['cookies'],
            new RememberTokenManager($this->clock),
            $this->events,
            rememberTokenStorage: $this->rememberTokens,
            userPersisterResolver: new UserPersisterResolver($this->authConfig, $this->container),
            providerName: 'users',
        );
    }

    public function broker(): PasswordResetBroker
    {
        $cache = new FakeCache($this->clock);

        return new PasswordResetBroker(
            $this->authConfig,
            new UserProviderResolver($this->authConfig, $this->container),
            new UserPersisterResolver($this->authConfig, $this->container),
            $this->tokens,
            $this->notifier,
            new BcryptPasswordHasher(4),
            new RateLimiter($cache, $this->clock),
            $this->events,
            $this->clock,
            $this->authManager,
        );
    }

    /**
     * Request a reset link and return the token that was sent.
     */
    public function requestToken(
        PasswordResetBroker $broker,
    ): string {
        $broker->sendResetLink(['email' => 'ada@example.com']);

        return array_last($this->notifier->sent)['token'];
    }
}

it('invalidates an existing session of the user after a password reset', function (): void {
    $world = new ResetSessionsWorld();
    $phone = $world->browser();
    $world->guardFor($phone)->login($world->user);
    $broker = $world->broker();
    $token = $world->requestToken($broker);

    $status = $broker->reset(['email' => 'ada@example.com'], $token, 'new-password');

    expect($status)->toBe(ResetStatus::PasswordReset)
        ->and($world->guardFor($phone)->user())->toBeNull();
});

it("revokes the user's remember tokens after a password reset", function (): void {
    $world = new ResetSessionsWorld();
    $phone = $world->browser();
    $world->guardFor($phone)->login($world->user, true);
    $broker = $world->broker();
    $token = $world->requestToken($broker);

    $broker->reset(['email' => 'ada@example.com'], $token, 'new-password');

    $phoneLater = ['session' => $world->browser()['session'], 'cookies' => $phone['cookies']];

    expect($world->rememberTokens->tokensFor('web', 7))->toBeEmpty()
        ->and($world->guardFor($phoneLater)->user())->toBeNull();
});

it('does not touch guards that use a different provider', function (): void {
    $world = new ResetSessionsWorld([
        'staff' => ['driver' => 'session', 'provider' => 'users'],
        'admin' => ['driver' => 'session', 'provider' => 'admins'],
    ]);
    $staffGuard = new RecordingOtherDeviceGuard('staff');
    $adminGuard = new RecordingOtherDeviceGuard('admin');
    $world->authManager->useGuard('staff', $staffGuard);
    $world->authManager->useGuard('admin', $adminGuard);
    $broker = $world->broker();
    $token = $world->requestToken($broker);

    $broker->reset(['email' => 'ada@example.com'], $token, 'new-password');

    expect($staffGuard->loggedOut)->toBe([$world->user])
        ->and($adminGuard->loggedOut)->toBeEmpty();
});

it('resets the password with the default guard config when the token driver is not installed', function (): void {
    $world = new ResetSessionsWorld([
        'session' => ['driver' => 'session', 'provider' => 'users'],
        'token' => ['driver' => 'token', 'provider' => 'users'],
    ]);
    $phone = $world->browser();
    $world->guardFor($phone)->login($world->user);
    $broker = $world->broker();
    $token = $world->requestToken($broker);

    $status = $broker->reset(['email' => 'ada@example.com'], $token, 'new-password');

    expect($status)->toBe(ResetStatus::PasswordReset)
        ->and($world->guardFor($phone)->user())->toBeNull();
});

it('does not end sessions when the reset fails', function (): void {
    $world = new ResetSessionsWorld();
    $phone = $world->browser();
    $world->guardFor($phone)->login($world->user);
    $broker = $world->broker();
    $world->requestToken($broker);

    $status = $broker->reset(['email' => 'ada@example.com'], 'wrong-token', 'new-password');

    expect($status)->toBe(ResetStatus::InvalidToken)
        ->and($world->guardFor($phone)->user())->toBe($world->user)
        ->and($world->persister->persisted())->toBeEmpty();
});

it('skips guards that do not support other device logout', function (): void {
    $registry = new GuardDriverRegistry();
    $registry->extend('plain', fn (string $name): GuardInterface => new FakeGuard($name));
    $world = new ResetSessionsWorld(
        [
            'web' => ['driver' => 'session', 'provider' => 'users'],
            'plain' => ['driver' => 'plain', 'provider' => 'users'],
        ],
        $registry,
    );
    $phone = $world->browser();
    $world->guardFor($phone)->login($world->user);
    $broker = $world->broker();
    $token = $world->requestToken($broker);

    $status = $broker->reset(['email' => 'ada@example.com'], $token, 'new-password');

    expect($status)->toBe(ResetStatus::PasswordReset)
        ->and($world->guardFor($phone)->user())->toBeNull();
});
