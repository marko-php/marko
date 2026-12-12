<?php

declare(strict_types=1);

use Marko\Authentication\Database\Connection\DatabasePrimaryReadScope;
use Marko\Authentication\Database\Tests\Fixtures\ConnectionUserProvider;
use Marko\Authentication\Database\Tests\Fixtures\LaggingReplicaConnection;
use Marko\Authentication\Database\Tests\Fixtures\SqlitePasswordResetTokenConnection;
use Marko\Authentication\Guard\SessionGuard;
use Marko\Authentication\HasSessionVersionInterface;
use Marko\Authentication\Token\RememberTokenManager;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeCookieJar;
use Marko\Testing\Fake\FakeSession;
use Time\Duration;

/*
 * A real SessionGuard over a replica that still holds the rows as they were before a password reset ended
 * the other sessions: the primary has the new session version and a revoked remember token.
 */

const REMEMBER_PLAIN_TOKEN = 'plain-remember-token';

/**
 * @return array{lagging: LaggingReplicaConnection, tokenManager: RememberTokenManager}
 */
function laggingUsers(
    string $primaryVersion,
    bool $primaryTokenRevoked,
    string $replicaVersion,
    bool $replicaTokenRevoked,
): array {
    $tokenManager = new RememberTokenManager(
        new FakeClock('2026-01-01 12:00:00'),
        lifetime: Duration::fromMinutes(60),
    );
    $lagging = new LaggingReplicaConnection(
        new SqlitePasswordResetTokenConnection(),
        new SqlitePasswordResetTokenConnection(),
    );
    $rows = [
        [$lagging->primary, $primaryVersion, $primaryTokenRevoked],
        [$lagging->replica, $replicaVersion, $replicaTokenRevoked],
    ];

    foreach ($rows as [$database, $version, $revoked]) {
        $database->execute(
            'CREATE TABLE users (id INTEGER PRIMARY KEY, session_version TEXT NOT NULL, '
            . 'remember_token TEXT, remember_token_expires_at TEXT)',
        );
        $database->execute(
            'INSERT INTO users (id, session_version, remember_token, remember_token_expires_at) VALUES (?, ?, ?, ?)',
            $revoked
                ? [1, $version, null, null]
                : [1, $version, $tokenManager->hash(REMEMBER_PLAIN_TOKEN), '2026-02-01 00:00:00'],
        );
    }

    return ['lagging' => $lagging, 'tokenManager' => $tokenManager];
}

it('validates the session guard against the primary while the replica lags', function (
    array $primary,
    array $replica,
    ?string $sessionVersion,
    bool $challenge,
    bool $cookie,
    string $expected,
): void {
    ['lagging' => $lagging, 'tokenManager' => $tokenManager] = laggingUsers(...$primary, ...$replica);
    $session = new FakeSession();
    $session->start();
    $cookies = new FakeCookieJar();

    if ($sessionVersion !== null) {
        $session->set('auth_web_user_id', 1);
        $session->set('auth_web_session_version', $sessionVersion);
    }

    if ($challenge) {
        $session->set('auth_web_challenge_user_id', 1);
    }

    if ($cookie) {
        $cookies->set('remember_web', '1|' . REMEMBER_PLAIN_TOKEN, Duration::fromMinutes(60));
    }

    $guard = new SessionGuard(
        session: $session,
        provider: new ConnectionUserProvider($lagging),
        name: 'web',
        cookieJar: $cookies,
        tokenManager: $tokenManager,
        primaryReadScope: new DatabasePrimaryReadScope($lagging),
    );

    $found = $challenge
        ? $guard->pendingChallengeUser()
        : $guard->user();

    $version = $found instanceof HasSessionVersionInterface
        ? $found->getSessionVersion()
        : 'none';

    expect($version)->toBe($expected);
})->with([
    'a session whose version changed on the primary is logged out' => [
        'primary' => ['primaryVersion' => 'v2', 'primaryTokenRevoked' => true],
        'replica' => ['replicaVersion' => 'v1', 'replicaTokenRevoked' => true],
        'sessionVersion' => 'v1',
        'challenge' => false,
        'cookie' => false,
        'expected' => 'none',
    ],
    'a remember token revoked on the primary does not log back in' => [
        'primary' => ['primaryVersion' => 'v2', 'primaryTokenRevoked' => true],
        'replica' => ['replicaVersion' => 'v2', 'replicaTokenRevoked' => false],
        'sessionVersion' => null,
        'challenge' => false,
        'cookie' => true,
        'expected' => 'none',
    ],
    'a stale session falling through to a revoked remember token stays logged out' => [
        'primary' => ['primaryVersion' => 'v2', 'primaryTokenRevoked' => true],
        'replica' => ['replicaVersion' => 'v1', 'replicaTokenRevoked' => false],
        'sessionVersion' => 'v1',
        'challenge' => false,
        'cookie' => true,
        'expected' => 'none',
    ],
    'the pending challenge user is loaded from the primary' => [
        'primary' => ['primaryVersion' => 'v2', 'primaryTokenRevoked' => true],
        'replica' => ['replicaVersion' => 'v1', 'replicaTokenRevoked' => true],
        'sessionVersion' => null,
        'challenge' => true,
        'cookie' => false,
        'expected' => 'v2',
    ],
    'a valid session stays logged in' => [
        'primary' => ['primaryVersion' => 'v2', 'primaryTokenRevoked' => true],
        'replica' => ['replicaVersion' => 'v1', 'replicaTokenRevoked' => true],
        'sessionVersion' => 'v2',
        'challenge' => false,
        'cookie' => false,
        'expected' => 'v2',
    ],
]);

/*
 * attempt(): a password reset has just replaced the hash on the primary while the replica still holds the old one.
 */

/**
 * @return LaggingReplicaConnection A users table whose primary holds the new password and whose replica the old
 */
function laggingPasswordUsers(): LaggingReplicaConnection
{
    $lagging = new LaggingReplicaConnection(
        new SqlitePasswordResetTokenConnection(),
        new SqlitePasswordResetTokenConnection(),
    );

    foreach ([[$lagging->primary, 'new-password'], [$lagging->replica, 'old-password']] as [$database, $password]) {
        $database->execute(
            'CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT NOT NULL, password TEXT NOT NULL, '
            . 'session_version TEXT NOT NULL, remember_token TEXT, remember_token_expires_at TEXT)',
        );
        $database->execute(
            'INSERT INTO users (id, email, password, session_version) VALUES (?, ?, ?, ?)',
            [1, 'ada@example.com', password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]), 'v1'],
        );
    }

    return $lagging;
}

function laggingAttemptGuard(
    LaggingReplicaConnection $lagging,
): SessionGuard {
    $session = new FakeSession();
    $session->start();

    return new SessionGuard(
        session: $session,
        provider: new ConnectionUserProvider($lagging),
        name: 'web',
        primaryReadScope: new DatabasePrimaryReadScope($lagging),
    );
}

it('rejects the old password right after a reset when the replica lags', function (): void {
    $guard = laggingAttemptGuard(laggingPasswordUsers());

    expect($guard->attempt(['email' => 'ada@example.com', 'password' => 'old-password']))->toBeFalse()
        ->and($guard->check())->toBeFalse();
});

it('accepts the new password right after a reset when the replica lags', function (): void {
    $guard = laggingAttemptGuard(laggingPasswordUsers());

    expect($guard->attempt(['email' => 'ada@example.com', 'password' => 'new-password']))->toBeTrue()
        ->and($guard->check())->toBeTrue();
});

it('looks up the credentials user inside the primary read scope', function (): void {
    $lagging = laggingPasswordUsers();
    $provider = new ConnectionUserProvider($lagging);
    $user = (new DatabasePrimaryReadScope($lagging))->onPrimary(
        fn () => $provider->retrieveByCredentials(['email' => 'ada@example.com']),
    );

    expect($user?->getAuthPassword())->toStartWith('$2y$')
        ->and(password_verify('new-password', $user->getAuthPassword()))->toBeTrue()
        ->and(password_verify(
            'old-password',
            $provider->retrieveByCredentials(['email' => 'ada@example.com'])->getAuthPassword(),
        ))->toBeTrue();
});
