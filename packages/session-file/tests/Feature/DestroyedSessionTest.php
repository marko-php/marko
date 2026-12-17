<?php

declare(strict_types=1);

namespace Marko\Session\File\Tests\Feature;

use DateTimeImmutable;
use Marko\Core\Path\ProjectPaths;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Session\Config\SessionConfig;
use Marko\Session\File\Handler\FileSessionHandler;
use Marko\Session\Flash\SessionFlashData;
use Marko\Session\Middleware\SessionMiddleware;
use Marko\Session\Session;
use Marko\Session\SessionIdGenerator;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;

function destroyedSessionConfig(
    string $path,
): SessionConfig {
    return new SessionConfig(new FakeConfigRepository([
        'session.driver' => 'file',
        'session.lifetime' => 120,
        'session.expire_on_close' => false,
        'session.path' => $path,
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

function destroyedSessionHandler(
    string $path,
    FakeClock $clock,
): FileSessionHandler {
    return new FileSessionHandler(
        destroyedSessionConfig($path),
        $clock,
        new ProjectPaths(sys_get_temp_dir()),
        new SessionIdGenerator(),
    );
}

/**
 * A middleware and session over the real file handler. Registering a new
 * session replaces the handler PHP uses, so every simulated request that
 * needs a fresh process state builds its own harness.
 *
 * @return array{middleware: SessionMiddleware, session: Session}
 */
function destroyedSessionHarness(
    string $path,
    FakeClock $clock,
): array {
    $config = destroyedSessionConfig($path);
    $session = new Session(destroyedSessionHandler($path, $clock), $config);

    return [
        'middleware' => new SessionMiddleware($session, $config, $clock),
        'session' => $session,
    ];
}

function destroyedSessionRequest(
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
function destroyedSessionIssue(
    string $path,
    FakeClock $clock,
    array $data,
): string {
    $harness = destroyedSessionHarness($path, $clock);
    $session = $harness['session'];
    $response = destroyedSessionRequest($harness, null, function () use ($session, $data): Response {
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
function destroyedSessionDataSeenBy(
    string $path,
    FakeClock $clock,
    string $sessionId,
): array {
    $harness = destroyedSessionHarness($path, $clock);
    $session = $harness['session'];
    $seen = null;

    destroyedSessionRequest($harness, $sessionId, function () use ($session, &$seen): Response {
        $seen = $session->all();

        return new Response('later');
    });

    return $seen;
}

/**
 * @return array<int, string>
 */
function destroyedSessionFiles(
    string $path,
): array {
    return glob($path . '/sess_*') ?: [];
}

beforeEach(function (): void {
    $this->sessionPath = sys_get_temp_dir() . '/marko-destroyed-session-' . bin2hex(random_bytes(8));
    $this->clock = new FakeClock(new DateTimeImmutable('2026-10-06 12:00:00'));
});

afterEach(function (): void {
    foreach (destroyedSessionFiles($this->sessionPath) as $file) {
        unlink($file);
    }

    if (is_dir($this->sessionPath)) {
        rmdir($this->sessionPath);
    }
});

it('does not bring back a session another request destroyed', function (): void {
    $sessionId = destroyedSessionIssue($this->sessionPath, $this->clock, ['cart' => ['sku-1']]);
    $other = destroyedSessionHandler($this->sessionPath, $this->clock);
    $harness = destroyedSessionHarness($this->sessionPath, $this->clock);
    $session = $harness['session'];

    destroyedSessionRequest($harness, $sessionId, function () use ($session, $other, $sessionId): Response {
        $other->destroy($sessionId);
        $session->set('cart', ['sku-1', 'sku-2']);

        return new Response('cart');
    });
    $seenLater = destroyedSessionDataSeenBy($this->sessionPath, $this->clock, $sessionId);

    expect(is_file($this->sessionPath . '/sess_' . $sessionId))->toBeFalse()
        ->and(destroyedSessionFiles($this->sessionPath))->toBeEmpty()
        ->and($seenLater)->toBeEmpty();
});

it(
    'answers the request normally and without a cookie when its session was destroyed meanwhile',
    function (): void {
        $sessionId = destroyedSessionIssue($this->sessionPath, $this->clock, ['cart' => ['sku-1']]);
        $this->clock->travel('+61 minutes');
        $other = destroyedSessionHandler($this->sessionPath, $this->clock);
        $harness = destroyedSessionHarness($this->sessionPath, $this->clock);
        $session = $harness['session'];

        $response = destroyedSessionRequest(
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
            ->and(destroyedSessionFiles($this->sessionPath))->toBeEmpty();
    },
);

it('does not bring back a destroyed session when flash data ages', function (): void {
    $sessionId = destroyedSessionIssue($this->sessionPath, $this->clock, [
        SessionFlashData::SESSION_KEY => ['new' => ['notice' => 'saved'], 'current' => []],
    ]);
    $other = destroyedSessionHandler($this->sessionPath, $this->clock);
    $harness = destroyedSessionHarness($this->sessionPath, $this->clock);

    destroyedSessionRequest($harness, $sessionId, function () use ($other, $sessionId): Response {
        $other->destroy($sessionId);

        return new Response('page');
    });
    $seenLater = destroyedSessionDataSeenBy($this->sessionPath, $this->clock, $sessionId);

    expect(destroyedSessionFiles($this->sessionPath))->toBeEmpty()
        ->and($seenLater)->toBeEmpty();
});

it('stores a new session and resumes it on the next request', function (): void {
    $sessionId = destroyedSessionIssue($this->sessionPath, $this->clock, ['cart' => ['sku-1']]);
    $storedFiles = destroyedSessionFiles($this->sessionPath);
    $seenLater = destroyedSessionDataSeenBy($this->sessionPath, $this->clock, $sessionId);

    expect($sessionId)->not->toBe('')
        ->and($storedFiles)->toBe([$this->sessionPath . '/sess_' . $sessionId])
        ->and($seenLater['cart'])->toBe(['sku-1']);
});

it('does not bring back a session garbage collection removed during the request', function (): void {
    $sessionId = destroyedSessionIssue($this->sessionPath, $this->clock, ['cart' => ['sku-1']]);
    $laterClock = new FakeClock($this->clock->now()->modify('+3 hours'));
    $other = destroyedSessionHandler($this->sessionPath, $laterClock);
    $harness = destroyedSessionHarness($this->sessionPath, $this->clock);
    $session = $harness['session'];

    destroyedSessionRequest($harness, $sessionId, function () use ($session, $other): Response {
        $other->gc(120 * 60);
        $session->set('cart', ['sku-1', 'sku-2']);

        return new Response('cart');
    });
    $seenLater = destroyedSessionDataSeenBy($this->sessionPath, $this->clock, $sessionId);

    expect(destroyedSessionFiles($this->sessionPath))->toBeEmpty()
        ->and($seenLater)->toBeEmpty();
});
