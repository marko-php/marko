<?php

declare(strict_types=1);

use Marko\Authentication\CanResetPasswordInterface;
use Marko\Authentication\Config\AuthConfig;
use Marko\Authentication\Contracts\ResetLinkNotifierInterface;
use Marko\Authentication\Contracts\UserPersisterInterface;
use Marko\Authentication\Contracts\UserProviderInterface;
use Marko\Authentication\Database\Tests\Fixtures\LaggingReplicaConnection;
use Marko\Authentication\Database\Tests\Fixtures\PasswordResetTokenTable;
use Marko\Authentication\Database\Tests\Fixtures\ResettableUser;
use Marko\Authentication\Database\Tests\Fixtures\SqlitePasswordResetTokenConnection;
use Marko\Authentication\Hashing\BcryptPasswordHasher;
use Marko\Authentication\PasswordReset\PasswordResetBroker;
use Marko\Authentication\PasswordReset\ResetLinkStatus;
use Marko\Authentication\PasswordReset\ResetStatus;
use Marko\Authentication\UserPersisterResolver;
use Marko\Authentication\UserProviderResolver;
use Marko\Cache\CacheOperations;
use Marko\Cache\Config\CacheConfig;
use Marko\Cache\Memory\Driver\ArrayCacheDriver;
use Marko\Core\Container\Container;
use Marko\Core\Path\ProjectPaths;
use Marko\Database\PgSql\Query\PgSqlQueryBuilderFactory;
use Marko\RateLimiter\RateLimiter;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeEventDispatcher;
use Marko\Testing\Fake\FakeUserPersister;
use Marko\Testing\Fake\FakeUserProvider;

/*
 * The full "forgot password" flow of PasswordResetBroker with its tokens in the password_reset_tokens table.
 */

beforeEach(function (): void {
    $this->clock = new FakeClock(new DateTimeImmutable('2026-10-06 12:00:00 UTC'));
    $this->connection = new SqlitePasswordResetTokenConnection();
    $this->user = new ResettableUser(id: 7);
    $this->persister = new FakeUserPersister();
    $this->notifier = new class () implements ResetLinkNotifierInterface
    {
        public string $token = '';

        public function send(
            CanResetPasswordInterface $user,
            string $token,
        ): void {
            $this->token = $token;
        }
    };

    $container = new Container();
    $container->instance(UserProviderInterface::class, new FakeUserProvider([7 => $this->user]));
    $container->instance(UserPersisterInterface::class, $this->persister);
    $authConfig = new AuthConfig(new FakeConfigRepository([
        'authentication.password_reset.provider' => 'users',
        'authentication.password_reset.expire_seconds' => 3600,
        'authentication.password_reset.throttle_seconds' => 60,
    ]));
    $cache = new ArrayCacheDriver(new CacheConfig(
        new FakeConfigRepository([
            'cache.path' => sys_get_temp_dir(),
            'cache.default_ttl' => 3600,
            'cache.driver' => 'array',
        ]),
        new ProjectPaths(),
    ), $this->clock, new CacheOperations());

    $this->broker = new PasswordResetBroker(
        authConfig: $authConfig,
        userProviderResolver: new UserProviderResolver($authConfig, $container),
        userPersisterResolver: new UserPersisterResolver($authConfig, $container),
        passwordResetTokenRepository: PasswordResetTokenTable::repository(
            $this->connection,
            new PgSqlQueryBuilderFactory($this->connection, new Container()),
        ),
        resetLinkNotifier: $this->notifier,
        passwordHasher: new BcryptPasswordHasher(cost: 4),
        rateLimiter: new RateLimiter($cache, $this->clock),
        eventDispatcher: new FakeEventDispatcher(),
        clock: $this->clock,
    );
});

/**
 * A broker whose token table sits behind a lagging replica: the replica still holds a token row for user 7
 * (hash of $token), the primary holds none, as after the token was used or replaced.
 */
function brokerBehindStaleReplica(
    string $token,
): PasswordResetBroker {
    $clock = new FakeClock(new DateTimeImmutable('2026-10-06 12:00:00 UTC'));
    $connection = new LaggingReplicaConnection(
        new SqlitePasswordResetTokenConnection(),
        new SqlitePasswordResetTokenConnection(),
    );
    PasswordResetTokenTable::repository(
        $connection->replica,
        new PgSqlQueryBuilderFactory($connection->replica, new Container()),
    )
        ->store(7, hash('sha256', $token), $clock->now());
    $container = new Container();
    $container->instance(UserProviderInterface::class, new FakeUserProvider([7 => new ResettableUser(id: 7)]));
    $container->instance(UserPersisterInterface::class, new FakeUserPersister());
    $authConfig = new AuthConfig(new FakeConfigRepository([
        'authentication.password_reset.provider' => 'users',
        'authentication.password_reset.expire_seconds' => 3600,
        'authentication.password_reset.throttle_seconds' => 60,
    ]));
    $cache = new ArrayCacheDriver(new CacheConfig(
        new FakeConfigRepository([
            'cache.path' => sys_get_temp_dir(),
            'cache.default_ttl' => 3600,
            'cache.driver' => 'array',
        ]),
        new ProjectPaths(),
    ), $clock, new CacheOperations());

    return new PasswordResetBroker(
        authConfig: $authConfig,
        userProviderResolver: new UserProviderResolver($authConfig, $container),
        userPersisterResolver: new UserPersisterResolver($authConfig, $container),
        passwordResetTokenRepository: PasswordResetTokenTable::repository(
            $connection,
            new PgSqlQueryBuilderFactory($connection, new Container()),
        ),
        resetLinkNotifier: new class () implements ResetLinkNotifierInterface
        {
            public function send(
                CanResetPasswordInterface $user,
                string $token,
            ): void {}
        },
        passwordHasher: new BcryptPasswordHasher(cost: 4),
        rateLimiter: new RateLimiter($cache, $clock),
        eventDispatcher: new FakeEventDispatcher(),
        clock: $clock,
    );
}

it('rejects a reset when only a stale replica still holds the token', function (): void {
    $broker = brokerBehindStaleReplica('stale-token');

    $status = $broker->reset(['identifier' => 7], 'stale-token', 'new-password');

    expect($status)->toBe(ResetStatus::InvalidToken);
});

it('reports a token invalid when only a stale replica still holds it', function (): void {
    $broker = brokerBehindStaleReplica('stale-token');

    expect($broker->tokenIsValid(['identifier' => 7], 'stale-token'))->toBeFalse();
});

it('stores the hash of the sent token and redeems it once', function (): void {
    $sent = $this->broker->sendResetLink(['identifier' => 7]);
    $stored = $this->connection->rows();

    $reset = $this->broker->reset(['identifier' => 7], $this->notifier->token, 'new-password');
    $replayed = $this->broker->reset(['identifier' => 7], $this->notifier->token, 'other-password');

    expect($sent)->toBe(ResetLinkStatus::Sent)
        ->and($stored[0]['token_hash'])->toBe(hash('sha256', $this->notifier->token))
        ->and($reset)->toBe(ResetStatus::PasswordReset)
        ->and(password_verify('new-password', $this->user->getAuthPassword()))->toBeTrue()
        ->and($this->persister->wasPersisted($this->user))->toBeTrue()
        ->and($replayed)->toBe(ResetStatus::InvalidToken)
        ->and($this->connection->rows())->toBeEmpty();
});

it('checks a stored token without deleting its row', function (): void {
    $this->broker->sendResetLink(['identifier' => 7]);
    $stored = $this->connection->rows();

    $valid = $this->broker->tokenIsValid(['identifier' => 7], $this->notifier->token);
    $wrong = $this->broker->tokenIsValid(['identifier' => 7], str_repeat('a', 128));
    $this->clock->travel('+3600 seconds');
    $expired = $this->broker->tokenIsValid(['identifier' => 7], $this->notifier->token);

    expect($valid)->toBeTrue()
        ->and($wrong)->toBeFalse()
        ->and($expired)->toBeFalse()
        ->and($this->connection->rows())->toBe($stored);
    $this->persister->assertNothingPersisted();
});

it('rejects a stored token once it is expire_seconds old', function (): void {
    $this->broker->sendResetLink(['identifier' => 7]);
    $this->clock->travel('+3600 seconds');

    $status = $this->broker->reset(['identifier' => 7], $this->notifier->token, 'new-password');

    expect($status)->toBe(ResetStatus::InvalidToken);
    $this->persister->assertNothingPersisted();
});
