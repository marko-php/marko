<?php

declare(strict_types=1);

namespace Marko\Session\Database\Tests\Feature;

use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Sqlite\Sql\SqliteGenerator;
use Marko\Database\Sqlite\Tests\Fixtures\SqliteTestDatabase;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Session\Config\SessionConfig;
use Marko\Session\Database\Handler\DatabaseSessionHandler;
use Marko\Session\Database\Tests\Fixtures\SessionTable;
use Marko\Session\Flash\SessionFlashData;
use Marko\Session\Middleware\SessionMiddleware;
use Marko\Session\Session;
use Marko\Session\SessionIdGenerator;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;

function destroyedDatabaseSessionConfig(): SessionConfig
{
    return new SessionConfig(new FakeConfigRepository([
        'session.driver' => 'database',
        'session.lifetime' => SessionTable::LIFETIME_MINUTES,
        'session.expire_on_close' => false,
        'session.path' => '',
        'session.cookie.name' => 'marko_session',
        'session.cookie.path' => '/',
        'session.cookie.domain' => '',
        'session.cookie.secure' => true,
        'session.cookie.httponly' => true,
        'session.cookie.samesite' => 'lax',
        'session.gc_probability' => 0,
        'session.gc_divisor' => 100,
    ]));
}

function destroyedDatabaseSessionHandler(
    ConnectionInterface $connection,
    FakeClock $clock,
): DatabaseSessionHandler {
    return new DatabaseSessionHandler(
        $connection,
        destroyedDatabaseSessionConfig(),
        $clock,
        new SessionIdGenerator(),
    );
}

/**
 * A middleware and session over the real database handler. Registering a new
 * session replaces the handler PHP uses, so every simulated request that
 * needs a fresh process state builds its own harness.
 *
 * @return array{middleware: SessionMiddleware, session: Session}
 */
function destroyedDatabaseSessionHarness(
    ConnectionInterface $connection,
    FakeClock $clock,
): array {
    $config = destroyedDatabaseSessionConfig();
    $session = new Session(destroyedDatabaseSessionHandler($connection, $clock), $config);

    return [
        'middleware' => new SessionMiddleware($session, $config, $clock),
        'session' => $session,
    ];
}

function destroyedDatabaseSessionRequest(
    array $harness,
    ?string $sessionId,
    callable $controller,
): Response {
    $request = new Request(
        server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/'],
        cookies: $sessionId === null ? [] : ['marko_session' => $sessionId],
    );

    try {
        return $harness['middleware']->handle($request, $controller);
    } finally {
        $harness['session']->reset();
    }
}

/**
 * Stores a session holding the given data and returns its id.
 *
 * @param array<string, mixed> $data
 */
function destroyedDatabaseSessionIssue(
    ConnectionInterface $connection,
    FakeClock $clock,
    array $data,
): string {
    $harness = destroyedDatabaseSessionHarness($connection, $clock);
    $session = $harness['session'];
    $response = destroyedDatabaseSessionRequest($harness, null, function () use ($session, $data): Response {
        foreach ($data as $key => $value) {
            $session->set($key, $value);
        }

        return new Response('issued');
    });

    return $response->cookies()[0]->value();
}

/**
 * What a later request with the old cookie sees, in a fresh session.
 *
 * @return array<string, mixed>
 */
function destroyedDatabaseSessionDataSeenBy(
    ConnectionInterface $connection,
    FakeClock $clock,
    string $sessionId,
): array {
    $harness = destroyedDatabaseSessionHarness($connection, $clock);
    $session = $harness['session'];
    $seen = null;

    destroyedDatabaseSessionRequest($harness, $sessionId, function () use ($session, &$seen): Response {
        $seen = $session->all();

        return new Response('later');
    });

    return $seen;
}

/**
 * @return array<int, array<string, mixed>>
 */
function destroyedDatabaseSessionRows(
    ConnectionInterface $connection,
): array {
    return $connection->query('SELECT id FROM sessions');
}

beforeEach(function (): void {
    $this->database = new SqliteTestDatabase(SqliteTestDatabase::FILE);
    $this->connection = $this->database->connection;
    SessionTable::create($this->connection, new SqliteGenerator(DatabaseTimezoneConfig::fromName('UTC')));
    $this->clock = SessionTable::clock();
});

afterEach(function (): void {
    $this->database->dispose();
});

it('does not bring back a session another request destroyed', function (): void {
    $sessionId = destroyedDatabaseSessionIssue($this->connection, $this->clock, ['cart' => ['sku-1']]);
    $other = destroyedDatabaseSessionHandler($this->connection, $this->clock);
    $harness = destroyedDatabaseSessionHarness($this->connection, $this->clock);
    $session = $harness['session'];

    destroyedDatabaseSessionRequest($harness, $sessionId, function () use ($session, $other, $sessionId): Response {
        $other->destroy($sessionId);
        $session->set('cart', ['sku-1', 'sku-2']);

        return new Response('cart');
    });
    $seenLater = destroyedDatabaseSessionDataSeenBy($this->connection, $this->clock, $sessionId);

    expect(destroyedDatabaseSessionRows($this->connection))->toBeEmpty()
        ->and($seenLater)->toBeEmpty();
});

it(
    'answers the request normally and without a cookie when its session was destroyed meanwhile',
    function (): void {
        $sessionId = destroyedDatabaseSessionIssue($this->connection, $this->clock, ['cart' => ['sku-1']]);
        $this->clock->travel('+61 minutes');
        $other = destroyedDatabaseSessionHandler($this->connection, $this->clock);
        $harness = destroyedDatabaseSessionHarness($this->connection, $this->clock);
        $session = $harness['session'];

        $response = destroyedDatabaseSessionRequest(
            $harness,
            $sessionId,
            function () use ($session, $other, $sessionId): Response {
                $other->destroy($sessionId);
                $session->set('cart', ['sku-1', 'sku-2']);

                return new Response('cart');
            },
        );

        expect($response->body())->toBe('cart')
            ->and($response->cookies())->toBeEmpty()
            ->and(destroyedDatabaseSessionRows($this->connection))->toBeEmpty();
    },
);

it('does not bring back a destroyed session when flash data ages', function (): void {
    $sessionId = destroyedDatabaseSessionIssue($this->connection, $this->clock, [
        SessionFlashData::SESSION_KEY => ['new' => ['notice' => 'saved'], 'current' => []],
    ]);
    $other = destroyedDatabaseSessionHandler($this->connection, $this->clock);
    $harness = destroyedDatabaseSessionHarness($this->connection, $this->clock);

    destroyedDatabaseSessionRequest($harness, $sessionId, function () use ($other, $sessionId): Response {
        $other->destroy($sessionId);

        return new Response('page');
    });
    $seenLater = destroyedDatabaseSessionDataSeenBy($this->connection, $this->clock, $sessionId);

    expect(destroyedDatabaseSessionRows($this->connection))->toBeEmpty()
        ->and($seenLater)->toBeEmpty();
});

it('stores a new session and resumes it on the next request', function (): void {
    $sessionId = destroyedDatabaseSessionIssue($this->connection, $this->clock, ['cart' => ['sku-1']]);
    $storedRows = destroyedDatabaseSessionRows($this->connection);
    $seenLater = destroyedDatabaseSessionDataSeenBy($this->connection, $this->clock, $sessionId);

    expect($sessionId)->not->toBe('')
        ->and($storedRows)->toBe([['id' => $sessionId]])
        ->and($seenLater['cart'])->toBe(['sku-1']);
});

it('does not bring back a session garbage collection removed during the request', function (): void {
    $sessionId = destroyedDatabaseSessionIssue($this->connection, $this->clock, ['cart' => ['sku-1']]);
    $laterClock = new FakeClock($this->clock->now()->modify('+3 hours'));
    $other = destroyedDatabaseSessionHandler($this->connection, $laterClock);
    $harness = destroyedDatabaseSessionHarness($this->connection, $this->clock);
    $session = $harness['session'];

    destroyedDatabaseSessionRequest($harness, $sessionId, function () use ($session, $other): Response {
        $other->gc(SessionTable::LIFETIME_MINUTES * 60);
        $session->set('cart', ['sku-1', 'sku-2']);

        return new Response('cart');
    });
    $seenLater = destroyedDatabaseSessionDataSeenBy($this->connection, $this->clock, $sessionId);

    expect(destroyedDatabaseSessionRows($this->connection))->toBeEmpty()
        ->and($seenLater)->toBeEmpty();
});
