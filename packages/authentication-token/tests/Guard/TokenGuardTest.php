<?php

declare(strict_types=1);

namespace Marko\AuthenticationToken\Tests\Guard;

use Marko\Authentication\AuthenticatableInterface;
use Marko\Authentication\Contracts\AbilityScopedGuardInterface;
use Marko\Authentication\Contracts\GuardInterface;
use Marko\Authentication\Contracts\StatelessGuardInterface;
use Marko\Authentication\Contracts\UserProviderInterface;
use Marko\Authentication\Exceptions\AuthException;
use Marko\AuthenticationToken\Contracts\TokenRepositoryInterface;
use Marko\AuthenticationToken\Entity\PersonalAccessToken;
use Marko\AuthenticationToken\Event\TokenAuthenticationFailedEvent;
use Marko\AuthenticationToken\Event\TokenFailureReason;
use Marko\AuthenticationToken\Exceptions\StatelessGuardException;
use Marko\AuthenticationToken\Guard\TokenGuard;
use Marko\AuthenticationToken\Http\CurrentRequest;
use Marko\Core\Contracts\ResettableInterface;
use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Routing\Http\Request;
use Marko\Testing\Fake\FakeAuthenticatable;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeEventDispatcher;
use Marko\Testing\Fake\FakeUserProvider;
use RuntimeException;

function makeRequest(
    string $authHeader = '',
): Request {
    $server = ['REMOTE_ADDR' => '203.0.113.9'];

    if ($authHeader !== '') {
        $server['HTTP_AUTHORIZATION'] = $authHeader;
    }

    return new Request(server: $server);
}

function makeCurrentRequest(
    string $authHeader = '',
): CurrentRequest {
    $currentRequest = new CurrentRequest();
    $currentRequest->set(makeRequest($authHeader));

    return $currentRequest;
}

function makeRepository(
    ?PersonalAccessToken $token = null,
): TokenRepositoryInterface {
    return new readonly class ($token) implements TokenRepositoryInterface
    {
        public function __construct(
            private ?PersonalAccessToken $token,
        ) {}

        public function find(
            int $id,
        ): ?PersonalAccessToken {
            return null;
        }

        public function findByToken(
            string $tokenHash,
        ): ?PersonalAccessToken {
            return $this->token;
        }

        public function create(
            PersonalAccessToken $token,
        ): PersonalAccessToken {
            return $token;
        }

        public function revoke(
            int $id,
        ): void {}

        public function revokeAllForUser(
            string $type,
            int|string $id,
        ): void {}
    };
}

/**
 * A repository that counts how often a token is looked up.
 */
class TokenGuardTestCountingRepository implements TokenRepositoryInterface
{
    public int $lookups = 0;

    public function find(
        int $id,
    ): ?PersonalAccessToken {
        return null;
    }

    public function findByToken(
        string $tokenHash,
    ): ?PersonalAccessToken {
        $this->lookups++;

        return makeToken();
    }

    public function create(
        PersonalAccessToken $token,
    ): PersonalAccessToken {
        return $token;
    }

    public function revoke(
        int $id,
    ): void {}

    public function revokeAllForUser(
        string $type,
        int|string $id,
    ): void {}
}

function makeUserProvider(
    ?AuthenticatableInterface $user = null,
): UserProviderInterface {
    return new FakeUserProvider($user !== null ? [$user->getAuthIdentifier() => $user] : []);
}

/**
 * A user provider that counts how often it is asked for a user, and can throw on its first call.
 */
class TokenGuardTestCountingUserProvider extends FakeUserProvider
{
    public int $calls = 0;

    /**
     * @param array<int|string, AuthenticatableInterface> $users
     */
    public function __construct(
        array $users = [],
        private readonly bool $throwOnFirstCall = false,
    ) {
        parent::__construct($users);
    }

    public function retrieveById(
        int|string $identifier,
    ): ?AuthenticatableInterface {
        $this->calls++;

        if (
            $this->throwOnFirstCall
            && $this->calls === 1
        ) {
            throw new RuntimeException('The user store is unavailable');
        }

        return parent::retrieveById($identifier);
    }
}

function makeGuardWithProvider(
    TokenRepositoryInterface $repository,
    CurrentRequest $currentRequest,
    UserProviderInterface $provider,
): TokenGuard {
    return new TokenGuard(
        repository: $repository,
        currentRequest: $currentRequest,
        clock: new FakeClock('2026-01-01 12:00:00+00:00'),
        databaseTimezoneConfig: DatabaseTimezoneConfig::fromName('UTC'),
        provider: $provider,
    );
}

/**
 * A distinct user model, to prove a token issued for one model never
 * authenticates another that shares its id.
 */
class TokenGuardTestAdminUser extends FakeAuthenticatable {}

function makeToken(
    ?string $expiresAt = null,
    ?string $abilities = null,
    string $tokenableType = FakeAuthenticatable::class,
): PersonalAccessToken {
    $token = new PersonalAccessToken();
    $token->id = 5;
    $token->tokenableId = 1;
    $token->tokenableType = $tokenableType;
    $token->expiresAt = $expiresAt;
    $token->abilities = $abilities;

    return $token;
}

function makeGuard(
    TokenRepositoryInterface $repository,
    CurrentRequest $currentRequest,
    ?AuthenticatableInterface $user = null,
    string $now = '2026-01-01 12:00:00',
    ?FakeEventDispatcher $eventDispatcher = null,
    string $name = 'token',
): TokenGuard {
    return new TokenGuard(
        repository: $repository,
        currentRequest: $currentRequest,
        clock: new FakeClock($now . '+00:00'),
        databaseTimezoneConfig: DatabaseTimezoneConfig::fromName('UTC'),
        provider: makeUserProvider($user),
        name: $name,
        eventDispatcher: $eventDispatcher,
    );
}

it('implements GuardInterface from marko/authentication', function (): void {
    expect(class_exists(TokenGuard::class))->toBeTrue()
        ->and(in_array(GuardInterface::class, class_implements(TokenGuard::class), true))->toBeTrue();
});

it('implements StatelessGuardInterface with a Bearer challenge', function (): void {
    $guard = makeGuard(makeRepository(), makeCurrentRequest());

    expect($guard)->toBeInstanceOf(StatelessGuardInterface::class)
        ->and($guard->getChallenge())->toBe('Bearer');
});

it('reports the configured guard name', function (): void {
    expect(makeGuard(makeRepository(), makeCurrentRequest(), name: 'api')->getName())->toBe('api');
});

it('extracts Bearer token from Authorization header', function (): void {
    $guard = makeGuard(makeRepository(), makeCurrentRequest('Bearer my-secret-token'));

    expect($guard->extractToken())->toBe('my-secret-token');
});

it('returns null user when no Authorization header is present', function (): void {
    $guard = makeGuard(makeRepository(), makeCurrentRequest());

    expect($guard->user())->toBeNull();
});

it('returns null user when token is not found or revoked', function (): void {
    $guard = makeGuard(makeRepository(), makeCurrentRequest('Bearer some-revoked-token'));

    expect($guard->user())->toBeNull();
});

it('looks up no token and dispatches no event outside a request', function (): void {
    $events = new FakeEventDispatcher();
    $repository = new TokenGuardTestCountingRepository();
    $guard = makeGuard(
        $repository,
        new CurrentRequest(),
        new FakeAuthenticatable(id: 1),
        eventDispatcher: $events,
    );

    expect(fn () => $guard->user())->toThrow(AuthException::class, 'no HTTP request is being handled')
        ->and(fn () => $guard->id())->toThrow(AuthException::class, 'no HTTP request is being handled')
        ->and($guard->check())->toBeFalse()
        ->and($guard->guest())->toBeTrue()
        ->and($repository->lookups)->toBe(0)
        ->and($events->dispatched)->toBeEmpty();
});

it('denies every ability and extracts no token outside a request', function (): void {
    $guard = makeGuard(
        makeRepository(makeToken()),
        new CurrentRequest(),
        new FakeAuthenticatable(id: 1),
    );

    expect($guard->hasAbility('read'))->toBeFalse()
        ->and($guard->extractToken())->toBeNull();
});

it('checks token abilities for fine-grained authorization', function (): void {
    $guard = makeGuard(
        makeRepository(makeToken(abilities: json_encode(['read', 'write']))),
        makeCurrentRequest('Bearer valid-token'),
        new FakeAuthenticatable(id: 1),
    );

    expect($guard->hasAbility('read'))->toBeTrue()
        ->and($guard->hasAbility('write'))->toBeTrue()
        ->and($guard->hasAbility('delete'))->toBeFalse();
});

it('implements AbilityScopedGuardInterface so the Gate enforces token abilities', function (): void {
    expect(makeGuard(makeRepository(), makeCurrentRequest()))->toBeInstanceOf(AbilityScopedGuardInterface::class);
});

it('grants every ability to a token issued with an empty abilities list', function (): void {
    $guard = makeGuard(
        makeRepository(makeToken(abilities: json_encode([]))),
        makeCurrentRequest('Bearer valid-token'),
        new FakeAuthenticatable(id: 1),
    );

    expect($guard->hasAbility('read'))->toBeTrue()
        ->and($guard->hasAbility('delete'))->toBeTrue();
});

it('grants every ability to a token whose abilities column is null', function (): void {
    $guard = makeGuard(
        makeRepository(makeToken()),
        makeCurrentRequest('Bearer valid-token'),
        new FakeAuthenticatable(id: 1),
    );

    expect($guard->hasAbility('anything'))->toBeTrue();
});

it('grants every ability to a token issued with the * wildcard', function (): void {
    $guard = makeGuard(
        makeRepository(makeToken(abilities: json_encode(['*']))),
        makeCurrentRequest('Bearer valid-token'),
        new FakeAuthenticatable(id: 1),
    );

    expect($guard->hasAbility('read'))->toBeTrue()
        ->and($guard->hasAbility('posts:delete'))->toBeTrue();
});

it('matches abilities exactly, with no prefix or partial matching', function (): void {
    $guard = makeGuard(
        makeRepository(makeToken(abilities: json_encode(['posts:read']))),
        makeCurrentRequest('Bearer valid-token'),
        new FakeAuthenticatable(id: 1),
    );

    expect($guard->hasAbility('posts:read'))->toBeTrue()
        ->and($guard->hasAbility('posts'))->toBeFalse()
        ->and($guard->hasAbility('posts:*'))->toBeFalse()
        ->and($guard->hasAbility('POSTS:READ'))->toBeFalse();
});

it('denies every ability when the abilities column is not a JSON array', function (): void {
    $guard = makeGuard(
        makeRepository(makeToken(abilities: 'not-json')),
        makeCurrentRequest('Bearer valid-token'),
        new FakeAuthenticatable(id: 1),
    );

    expect($guard->hasAbility('read'))->toBeFalse();
});

it('denies every ability without a bearer token', function (): void {
    $guard = makeGuard(makeRepository(makeToken(abilities: json_encode([]))), makeCurrentRequest());

    expect($guard->hasAbility('read'))->toBeFalse();
});

it('denies every ability when the token\'s user no longer exists', function (): void {
    $guard = makeGuard(
        makeRepository(makeToken(abilities: json_encode(['posts:read']))),
        makeCurrentRequest('Bearer orphan-token'),
    );

    expect($guard->check())->toBeFalse()
        ->and($guard->hasAbility('posts:read'))->toBeFalse();
});

it(
    'denies every ability when the provider returns a user of another type than the token was issued for',
    function (): void {
        $guard = makeGuard(
            makeRepository(makeToken(
                abilities: json_encode(['posts:read']),
                tokenableType: TokenGuardTestAdminUser::class,
            )),
            makeCurrentRequest('Bearer admin-token'),
            new FakeAuthenticatable(id: 1),
        );

        expect($guard->check())->toBeFalse()
            ->and($guard->hasAbility('posts:read'))->toBeFalse();
    },
);

it('denies an unrestricted token whose user no longer exists', function (?string $abilities): void {
    $guard = makeGuard(
        makeRepository(makeToken(abilities: $abilities)),
        makeCurrentRequest('Bearer orphan-token'),
    );

    expect($guard->check())->toBeFalse()
        ->and($guard->hasAbility('posts:read'))->toBeFalse();
})->with([
    'empty list' => ['[]'],
    'null column' => [null],
    'wildcard' => ['["*"]'],
]);

it(
    'resolves the user once per request when user() and hasAbility() are both called',
    function (array $users): void {
        $provider = new TokenGuardTestCountingUserProvider($users);
        $guard = makeGuardWithProvider(
            makeRepository(makeToken(abilities: json_encode(['posts:read']))),
            makeCurrentRequest('Bearer valid-token'),
            $provider,
        );

        $guard->user();
        $guard->hasAbility('posts:read');
        $guard->hasAbility('posts:read');

        expect($provider->calls)->toBe(1);
    },
)->with([
    'with a user' => [[1 => new FakeAuthenticatable(id: 1)]],
    'with nobody' => [[]],
]);

it('asks the user provider again after it threw', function (): void {
    $user = new FakeAuthenticatable(id: 1);
    $provider = new TokenGuardTestCountingUserProvider([1 => $user], throwOnFirstCall: true);
    $guard = makeGuardWithProvider(
        makeRepository(makeToken()),
        makeCurrentRequest('Bearer valid-token'),
        $provider,
    );

    expect(fn () => $guard->user())->toThrow(RuntimeException::class, 'The user store is unavailable')
        ->and($guard->user())->toBe($user)
        ->and($provider->calls)->toBe(2);
});

it('forgets the previous request\'s token when the next token lookup fails', function (): void {
    $repository = new class () implements TokenRepositoryInterface
    {
        private int $lookups = 0;

        public function find(
            int $id,
        ): ?PersonalAccessToken {
            return null;
        }

        public function findByToken(
            string $tokenHash,
        ): ?PersonalAccessToken {
            if (++$this->lookups > 1) {
                throw new RuntimeException('The token store is unavailable');
            }

            return makeToken();
        }

        public function create(
            PersonalAccessToken $token,
        ): PersonalAccessToken {
            return $token;
        }

        public function revoke(
            int $id,
        ): void {}

        public function revokeAllForUser(
            string $type,
            int|string $id,
        ): void {}
    };
    $currentRequest = makeCurrentRequest('Bearer first-token');
    $guard = makeGuard($repository, $currentRequest, new FakeAuthenticatable(id: 1));

    $guard->user();
    $currentRequest->set(makeRequest('Bearer second-token'));

    expect(fn () => $guard->user())->toThrow(RuntimeException::class, 'The token store is unavailable')
        ->and($guard->user())->toBeNull()
        ->and($guard->hasAbility('posts:read'))->toBeFalse();
});

it(
    'forgets the resolved user when the guard is reset and when the request changes',
    function (callable $moveOn): void {
        $provider = new TokenGuardTestCountingUserProvider([1 => new FakeAuthenticatable(id: 1)]);
        $currentRequest = makeCurrentRequest('Bearer valid-token');
        $guard = makeGuardWithProvider(makeRepository(makeToken()), $currentRequest, $provider);

        $guard->user();
        $moveOn($guard, $currentRequest);
        $guard->user();

        expect($provider->calls)->toBe(2);
    },
)->with([
    'reset' => [fn (TokenGuard $guard) => $guard->reset()],
    'new request' => [
        fn (TokenGuard $guard, CurrentRequest $currentRequest) => $currentRequest->set(
            makeRequest('Bearer valid-token'),
        ),
    ],
]);

it('forgets the resolved user when the user provider is replaced', function (): void {
    $replacement = new FakeAuthenticatable(id: 1);
    $guard = makeGuard(
        makeRepository(makeToken()),
        makeCurrentRequest('Bearer valid-token'),
        new FakeAuthenticatable(id: 1),
    );

    $guard->user();
    $guard->provider = makeUserProvider($replacement);

    expect($guard->user())->toBe($replacement);
});

it('rejects a token whose tokenable_type is a different model sharing the same id', function (): void {
    $guard = makeGuard(
        makeRepository(makeToken(tokenableType: 'App\\Customer\\Customer')),
        makeCurrentRequest('Bearer customer-token'),
        new FakeAuthenticatable(id: 1),
    );

    expect($guard->user())->toBeNull()
        ->and($guard->id())->toBeNull()
        ->and($guard->check())->toBeFalse();
});

it('rejects a token issued for a subclass when the provider returns its parent class', function (): void {
    $guard = makeGuard(
        makeRepository(makeToken(tokenableType: TokenGuardTestAdminUser::class)),
        makeCurrentRequest('Bearer admin-token'),
        new FakeAuthenticatable(id: 1),
    );

    expect($guard->user())->toBeNull();
});

it('accepts a user that is a subclass of the token tokenable_type', function (): void {
    $user = new TokenGuardTestAdminUser(id: 1);
    $guard = makeGuard(
        makeRepository(makeToken(tokenableType: FakeAuthenticatable::class)),
        makeCurrentRequest('Bearer valid-token'),
        $user,
    );

    expect($guard->user())->toBe($user);
});

it('returns null user when the token user no longer exists', function (): void {
    $guard = makeGuard(makeRepository(makeToken()), makeCurrentRequest('Bearer orphan-token'));

    expect($guard->user())->toBeNull();
});

it('authenticates user by hashing token and looking up in repository', function (): void {
    $user = new FakeAuthenticatable(id: 1);
    $guard = makeGuard(makeRepository(makeToken()), makeCurrentRequest('Bearer plain-text-token'), $user);

    expect($guard->user())->toBe($user)
        ->and($guard->id())->toBe(1)
        ->and($guard->check())->toBeTrue()
        ->and($guard->guest())->toBeFalse();
});

it('resolves the user for a token whose expiresAt is null', function (): void {
    $user = new FakeAuthenticatable(id: 1);
    $guard = makeGuard(makeRepository(makeToken()), makeCurrentRequest('Bearer valid-token'), $user);

    expect($guard->user())->toBe($user);
});

it('resolves the user for a token whose expiresAt is in the future', function (): void {
    $user = new FakeAuthenticatable(id: 1);
    $guard = makeGuard(
        makeRepository(makeToken(expiresAt: '2026-01-01 13:00:00')),
        makeCurrentRequest('Bearer valid-token'),
        $user,
    );

    expect($guard->user())->toBe($user);
});

it('treats a token whose expiresAt is in the past as unauthenticated and returns no user', function (): void {
    $guard = makeGuard(
        makeRepository(makeToken(expiresAt: '2026-01-01 11:00:00')),
        makeCurrentRequest('Bearer expired-token'),
        new FakeAuthenticatable(id: 1),
    );

    expect($guard->user())->toBeNull()
        ->and($guard->check())->toBeFalse();
});

it('accepts a token one second before it expires', function (): void {
    $user = new FakeAuthenticatable(id: 1);
    $guard = makeGuard(
        makeRepository(makeToken(expiresAt: '2026-01-01 12:00:00')),
        makeCurrentRequest('Bearer almost-expired-token'),
        $user,
        now: '2026-01-01 11:59:59',
    );

    expect($guard->user())->toBe($user);
});

it('rejects a token once the clock passes its expiry', function (): void {
    $clock = new FakeClock('2026-01-01 11:59:59');
    $clock->travel('+2 seconds');

    $guard = new TokenGuard(
        repository: makeRepository(makeToken(expiresAt: '2026-01-01 12:00:00')),
        currentRequest: makeCurrentRequest('Bearer just-expired-token'),
        clock: $clock,
        databaseTimezoneConfig: DatabaseTimezoneConfig::fromName('UTC'),
        provider: makeUserProvider(new FakeAuthenticatable(id: 1)),
    );

    expect($guard->user())->toBeNull();
});

/**
 * Resolve the user with the PHP default timezone switched for the duration.
 */
function userUnderDefaultTimezone(
    TokenGuard $guard,
    string $timezone,
): ?AuthenticatableInterface {
    $previous = date_default_timezone_get();
    date_default_timezone_set($timezone);

    try {
        return $guard->user();
    } finally {
        date_default_timezone_set($previous);
    }
}

it(
    'rejects a token whose stored expiry has passed when the PHP default timezone is not the database timezone',
    function (): void {
        $guard = makeGuard(
            makeRepository(makeToken(expiresAt: '2026-01-01 12:00:00')),
            makeCurrentRequest('Bearer expired-token'),
            new FakeAuthenticatable(id: 1),
            now: '2026-01-01 12:00:01',
        );

        expect(userUnderDefaultTimezone($guard, 'America/New_York'))->toBeNull();
    },
);

it(
    'accepts a token whose stored expiry is still ahead when the PHP default timezone is not the database timezone',
    function (): void {
        $user = new FakeAuthenticatable(id: 1);
        $guard = makeGuard(
            makeRepository(makeToken(expiresAt: '2026-01-01 12:00:00')),
            makeCurrentRequest('Bearer valid-token'),
            $user,
            now: '2026-01-01 11:59:59',
        );

        expect(userUnderDefaultTimezone($guard, 'Asia/Tokyo'))->toBe($user);
    },
);

it('returns false from hasAbility when the resolved token has expired', function (): void {
    $guard = makeGuard(
        makeRepository(makeToken(expiresAt: '2026-01-01 11:00:00', abilities: json_encode(['read']))),
        makeCurrentRequest('Bearer expired-token'),
        new FakeAuthenticatable(id: 1),
    );

    expect($guard->hasAbility('read'))->toBeFalse();
});

it('preserves the timing-safe SHA-256 hash lookup when resolving a token', function (): void {
    $rawToken = 'my-raw-token';
    $capturedHash = null;
    $repository = new class ($capturedHash) implements TokenRepositoryInterface
    {
        public function __construct(
            /** @noinspection PhpPropertyOnlyWrittenInspection - Reference property captures hash */
            private ?string &$capturedHash,
        ) {}

        public function find(
            int $id,
        ): ?PersonalAccessToken {
            return null;
        }

        public function findByToken(
            string $tokenHash,
        ): ?PersonalAccessToken {
            $this->capturedHash = $tokenHash;

            return makeToken();
        }

        public function create(
            PersonalAccessToken $token,
        ): PersonalAccessToken {
            return $token;
        }

        public function revoke(int $id): void {}

        public function revokeAllForUser(
            string $type,
            int|string $id,
        ): void {}
    };

    makeGuard($repository, makeCurrentRequest('Bearer ' . $rawToken), new FakeAuthenticatable(id: 1))->user();

    expect($capturedHash)->toBe(hash('sha256', $rawToken));
});

it('re-resolves the user when the current request changes', function (): void {
    $user = new FakeAuthenticatable(id: 1);
    $currentRequest = makeCurrentRequest('Bearer valid-token');
    $guard = makeGuard(makeRepository(makeToken()), $currentRequest, $user);

    $first = $guard->user();
    $currentRequest->set(makeRequest());
    $second = $guard->user();
    $currentRequest->set(makeRequest('Bearer valid-token'));
    $third = $guard->user();

    expect($first)->toBe($user)
        ->and($second)->toBeNull()
        ->and($third)->toBe($user);
});

it('forgets the resolved token on reset so a worker never holds a previous request', function (): void {
    $user = new FakeAuthenticatable(id: 1);
    $repository = new class (makeToken()) implements TokenRepositoryInterface
    {
        public int $lookups = 0;

        public function __construct(
            private readonly PersonalAccessToken $token,
        ) {}

        public function find(
            int $id,
        ): ?PersonalAccessToken {
            return null;
        }

        public function findByToken(
            string $tokenHash,
        ): ?PersonalAccessToken {
            $this->lookups++;

            return $this->token;
        }

        public function create(
            PersonalAccessToken $token,
        ): PersonalAccessToken {
            return $token;
        }

        public function revoke(
            int $id,
        ): void {}

        public function revokeAllForUser(
            string $type,
            int|string $id,
        ): void {}
    };
    $guard = makeGuard($repository, makeCurrentRequest('Bearer valid-token'), $user);

    $guard->user();
    $guard->user();
    $lookupsBeforeReset = $repository->lookups;
    $guard->reset();
    $afterReset = $guard->user();

    expect($guard)->toBeInstanceOf(ResettableInterface::class)
        ->and($lookupsBeforeReset)->toBe(1)
        ->and($repository->lookups)->toBe(2)
        ->and($afterReset)->toBe($user);
});

describe('stateful methods', function (): void {
    it('throws a stateless guard error from attempt, login, loginById and logout naming TokenManager', function (
        string $method,
        callable $call,
    ): void {
        $guard = makeGuard(makeRepository(), makeCurrentRequest(), name: 'api');

        try {
            $call($guard);
            $this->fail('Expected StatelessGuardException');
        } catch (StatelessGuardException $exception) {
            expect($exception)->toBeInstanceOf(AuthException::class)
                ->and($exception->getMessage())->toBe(
                    "Cannot call $method() on token guard 'api': token guards are stateless",
                )
                ->and($exception->getSuggestion())->toContain('TokenManager::createToken()')
                ->and($exception->getSuggestion())->toContain('TokenManager::revokeToken()');
        }
    })->with([
        'attempt' => ['attempt', fn (TokenGuard $guard) => $guard->attempt(['email' => 'a@b.c'])],
        'login' => ['login', fn (TokenGuard $guard) => $guard->login(new FakeAuthenticatable(id: 1))],
        'loginById' => ['loginById', fn (TokenGuard $guard) => $guard->loginById(1)],
        'logout' => ['logout', fn (TokenGuard $guard) => $guard->logout()],
    ]);
});

describe('failed authentication events', function (): void {
    it(
        'dispatches TokenAuthenticationFailedEvent with reason expired for an expired token without the token value',
        function (): void {
            $events = new FakeEventDispatcher();
            $guard = makeGuard(
                makeRepository(makeToken(expiresAt: '2026-01-01 11:00:00')),
                makeCurrentRequest('Bearer expired-secret-token'),
                new FakeAuthenticatable(id: 1),
                eventDispatcher: $events,
                name: 'api',
            );

            $guard->check();
            $guard->user();
            $guard->hasAbility('read');

            $dispatched = $events->dispatched(TokenAuthenticationFailedEvent::class);

            expect($dispatched)->toHaveCount(1)
                ->and($dispatched[0]->reason)->toBe(TokenFailureReason::Expired)
                ->and($dispatched[0]->guard)->toBe('api')
                ->and($dispatched[0]->tokenId)->toBe(5)
                ->and($dispatched[0]->ipAddress)->toBe('203.0.113.9')
                ->and(print_r($dispatched[0], true))->not->toContain('expired-secret-token')
                ->and(print_r($dispatched[0], true))->not->toContain(hash('sha256', 'expired-secret-token'));
        },
    );

    it('dispatches TokenAuthenticationFailedEvent with reason invalid for an unknown token', function (): void {
        $events = new FakeEventDispatcher();
        $guard = makeGuard(makeRepository(), makeCurrentRequest('Bearer unknown-token'), eventDispatcher: $events);

        $guard->user();

        $dispatched = $events->dispatched(TokenAuthenticationFailedEvent::class);

        expect($dispatched)->toHaveCount(1)
            ->and($dispatched[0]->reason)->toBe(TokenFailureReason::Invalid)
            ->and($dispatched[0]->tokenId)->toBeNull()
            ->and(print_r($dispatched[0], true))->not->toContain('unknown-token');
    });

    it('does not dispatch an event for a successful authentication or a missing token', function (): void {
        $events = new FakeEventDispatcher();
        $currentRequest = makeCurrentRequest('Bearer valid-token');
        $guard = makeGuard(
            makeRepository(makeToken()),
            $currentRequest,
            new FakeAuthenticatable(id: 1),
            eventDispatcher: $events,
        );

        $guard->user();
        $currentRequest->set(makeRequest());
        $guard->user();

        expect($events->dispatched)->toBeEmpty();
    });
});
