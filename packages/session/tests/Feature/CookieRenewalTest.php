<?php

declare(strict_types=1);

namespace Marko\Session\Tests\Feature;

use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Session\Config\SessionConfig;
use Marko\Session\Contracts\SessionHandlerInterface;
use Marko\Session\Middleware\SessionMiddleware;
use Marko\Session\Session;
use Marko\Session\SessionIdGenerator;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use RuntimeException;

/**
 * Keeps session payloads in an array, so a test can look at what was stored.
 */
class CookieRenewalMemoryHandler implements SessionHandlerInterface
{
    /** @var array<string, string> */
    public array $stored = [];

    public function open(
        string $path,
        string $name,
    ): bool {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(
        string $id,
    ): string|false {
        return $this->stored[$id] ?? '';
    }

    public function write(
        string $id,
        string $data,
    ): bool {
        $this->stored[$id] = $data;

        return true;
    }

    public function destroy(
        string $id,
    ): bool {
        unset($this->stored[$id]);

        return true;
    }

    public function gc(
        int $max_lifetime,
    ): int|false {
        return 0;
    }

    public function create_sid(): string
    {
        return (new SessionIdGenerator())->generate();
    }

    public function validateId(
        string $id,
    ): bool {
        return isset($this->stored[$id]);
    }

    public function updateTimestamp(
        string $id,
        string $data,
    ): bool {
        return true;
    }

    public function update(
        string $id,
        string $data,
    ): bool {
        if (!isset($this->stored[$id])) {
            return false;
        }

        $this->stored[$id] = $data;

        return true;
    }
}

/**
 * @return array{middleware: SessionMiddleware, session: Session, handler: CookieRenewalMemoryHandler, clock: FakeClock}
 */
function cookieRenewalHarness(): array
{
    $handler = new CookieRenewalMemoryHandler();
    $config = new SessionConfig(new FakeConfigRepository([
        'session.driver' => 'array',
        'session.lifetime' => 120,
        'session.expire_on_close' => false,
        'session.path' => '/tmp',
        'session.cookie.name' => 'marko_session',
        'session.cookie.path' => '/',
        'session.cookie.domain' => '',
        'session.cookie.secure' => true,
        'session.cookie.httponly' => true,
        'session.cookie.samesite' => 'lax',
        'session.gc_probability' => 100,
        'session.gc_divisor' => 100,
    ]));
    $session = new Session($handler, $config);
    $clock = new FakeClock('2026-03-02 12:00:00 UTC');

    return [
        'middleware' => new SessionMiddleware($session, $config, $clock),
        'session' => $session,
        'handler' => $handler,
        'clock' => $clock,
    ];
}

/**
 * Store a session payload the way an earlier request would have left it.
 * A null $sentAt stores no cookie time, like a session from before the upgrade.
 *
 * @param array<string, mixed> $data
 */
function cookieRenewalSeed(
    CookieRenewalMemoryHandler $handler,
    ?int $sentAt,
    array $data = ['user' => 7],
): string {
    $id = (new SessionIdGenerator())->generate();

    if ($sentAt !== null) {
        $data[SessionMiddleware::COOKIE_SENT_AT_KEY] = $sentAt;
    }

    $handler->stored[$id] = serialize($data);

    return $id;
}

/**
 * @return array<string, mixed>
 */
function cookieRenewalStored(
    CookieRenewalMemoryHandler $handler,
    string $id,
): array {
    return unserialize($handler->stored[$id]);
}

/**
 * Send one request through the middleware, then reset the session as the next request would find it.
 *
 * @param array{middleware: SessionMiddleware, session: Session, handler: CookieRenewalMemoryHandler, clock: FakeClock} $harness
 */
function cookieRenewalRequest(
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

function cookieRenewalPlain(): Response
{
    return new Response('ok');
}

describe('session cookie renewal', function (): void {
    it('renews the cookie expiry when a resumed session is saved past half its lifetime', function (): void {
        $harness = cookieRenewalHarness();
        $now = $harness['clock']->now()->getTimestamp();
        $id = cookieRenewalSeed($harness['handler'], $now - 70 * 60);

        $response = cookieRenewalRequest($harness, $id, fn (): Response => cookieRenewalPlain());
        $next = cookieRenewalRequest($harness, $id, fn (): Response => cookieRenewalPlain());

        expect($response->cookies())->toHaveCount(1)
            ->and($response->cookies()[0]->value())->toBe($id)
            ->and($response->cookies()[0]->expires())->toBe($now + 7200)
            ->and(cookieRenewalStored($harness['handler'], $id)[SessionMiddleware::COOKIE_SENT_AT_KEY])->toBe($now)
            ->and($next->cookies())->toBeEmpty();
    });

    it(
        'sends no session cookie when the session was destroyed by another request and the cookie is due',
        function (): void {
            $harness = cookieRenewalHarness();
            $now = $harness['clock']->now()->getTimestamp();
            $id = cookieRenewalSeed($harness['handler'], $now - 70 * 60);

            $response = cookieRenewalRequest($harness, $id, function () use ($harness, $id): Response {
                $harness['handler']->destroy($id);

                return cookieRenewalPlain();
            });

            expect($response->cookies())->toBeEmpty()
                ->and($harness['handler']->stored)->toBeEmpty();
        },
    );

    it('sends no cookie when a resumed session is saved before half its lifetime', function (): void {
        $harness = cookieRenewalHarness();
        $now = $harness['clock']->now()->getTimestamp();
        $id = cookieRenewalSeed($harness['handler'], $now - 59 * 60);

        $response = cookieRenewalRequest($harness, $id, fn (): Response => cookieRenewalPlain());

        expect($response->cookies())->toBeEmpty()
            ->and(cookieRenewalStored($harness['handler'], $id)[SessionMiddleware::COOKIE_SENT_AT_KEY])->toBe(
                $now - 59 * 60,
            );
    });

    it('sends no cookie when exactly half the lifetime has passed', function (): void {
        $harness = cookieRenewalHarness();
        $now = $harness['clock']->now()->getTimestamp();
        $id = cookieRenewalSeed($harness['handler'], $now - 3600);

        $response = cookieRenewalRequest($harness, $id, fn (): Response => cookieRenewalPlain());

        expect($response->cookies())->toBeEmpty();
    });

    it('renews the cookie of a session stored before the upgrade', function (): void {
        $harness = cookieRenewalHarness();
        $now = $harness['clock']->now()->getTimestamp();
        $id = cookieRenewalSeed($harness['handler'], null, ['cart' => ['sku-1']]);

        $response = cookieRenewalRequest($harness, $id, fn (): Response => cookieRenewalPlain());

        expect($response->cookies())->toHaveCount(1)
            ->and($response->cookies()[0]->value())->toBe($id)
            ->and(cookieRenewalStored($harness['handler'], $id))->toBe([
                'cart' => ['sku-1'],
                SessionMiddleware::COOKIE_SENT_AT_KEY => $now,
            ]);
    });

    it(
        'does not bring back the old session ID when a slow request that started before a login finishes after it, within half the lifetime',
        function (): void {
            $harness = cookieRenewalHarness();
            $now = $harness['clock']->now()->getTimestamp();
            $oldId = cookieRenewalSeed($harness['handler'], $now - 59 * 60);
            $newId = (new SessionIdGenerator())->generate();
            $browser = $oldId;

            $login = function () use ($harness, $oldId, $newId, $now, &$browser): Response {
                unset($harness['handler']->stored[$oldId]);
                $harness['handler']->stored[$newId] = serialize([
                    'user' => 7,
                    SessionMiddleware::COOKIE_SENT_AT_KEY => $now,
                ]);
                $browser = $newId;

                return cookieRenewalPlain();
            };

            $slow = cookieRenewalRequest($harness, $oldId, $login);

            foreach ($slow->cookies() as $cookie) {
                if ($cookie->name() === 'marko_session') {
                    $browser = $cookie->value();
                }
            }

            expect($browser)->toBe($newId);
        },
    );

    it('still sends no cookie when a visitor without a session only reads', function (): void {
        $harness = cookieRenewalHarness();
        $session = $harness['session'];

        $response = cookieRenewalRequest($harness, null, function () use ($session): Response {
            return new Response((string) $session->get('user', 'guest'));
        });

        expect($response->body())->toBe('guest')
            ->and($response->cookies())->toBeEmpty()
            ->and($harness['handler']->stored)->toBeEmpty();
    });

    it('sends one session cookie, not two, when the ID was regenerated', function (): void {
        $harness = cookieRenewalHarness();
        $now = $harness['clock']->now()->getTimestamp();
        $oldId = cookieRenewalSeed($harness['handler'], $now - 70 * 60);
        $session = $harness['session'];

        $response = cookieRenewalRequest($harness, $oldId, function () use ($session): Response {
            $session->regenerate();

            return cookieRenewalPlain();
        });

        expect($response->cookies())->toHaveCount(1)
            ->and($response->cookies()[0]->value())->not->toBe($oldId)
            ->and($response->cookies()[0]->value())->toBe(array_key_first($harness['handler']->stored))
            ->and($response->cookies()[0]->expires())->toBe($now + 7200);
    });

    it('measures the next renewal from the regenerated cookie', function (): void {
        $harness = cookieRenewalHarness();
        $now = $harness['clock']->now()->getTimestamp();
        $oldId = cookieRenewalSeed($harness['handler'], $now - 70 * 60);
        $session = $harness['session'];

        $first = cookieRenewalRequest($harness, $oldId, function () use ($session): Response {
            $session->regenerate();

            return cookieRenewalPlain();
        });
        $newId = $first->cookies()[0]->value();

        $harness['clock']->travel('+50 minutes');
        $early = cookieRenewalRequest($harness, $newId, fn (): Response => cookieRenewalPlain());

        $harness['clock']->travel('+11 minutes');
        $late = cookieRenewalRequest($harness, $newId, fn (): Response => cookieRenewalPlain());

        expect($early->cookies())->toBeEmpty()
            ->and($late->cookies())->toHaveCount(1)
            ->and($late->cookies()[0]->value())->toBe($newId);
    });

    it('renews the cookie on the next request when the controller threw past half the lifetime', function (): void {
        $harness = cookieRenewalHarness();
        $now = $harness['clock']->now()->getTimestamp();
        $sentAt = $now - 70 * 60;
        $id = cookieRenewalSeed($harness['handler'], $sentAt);
        $thrown = null;

        try {
            cookieRenewalRequest($harness, $id, function (): Response {
                throw new RuntimeException('controller failed');
            });
        } catch (RuntimeException $exception) {
            $thrown = $exception;
        }

        $storedAfterThrow = cookieRenewalStored($harness['handler'], $id)[SessionMiddleware::COOKIE_SENT_AT_KEY];
        $next = cookieRenewalRequest($harness, $id, fn (): Response => cookieRenewalPlain());

        expect($thrown)->toBeInstanceOf(RuntimeException::class)
            ->and($storedAfterThrow)->toBe($sentAt)
            ->and($next->cookies())->toHaveCount(1)
            ->and($next->cookies()[0]->value())->toBe($id);
    });

    it('sends no cookie when the controller already saved the resumed session itself', function (): void {
        $harness = cookieRenewalHarness();
        $now = $harness['clock']->now()->getTimestamp();
        $id = cookieRenewalSeed($harness['handler'], $now - 70 * 60);
        $session = $harness['session'];

        $response = cookieRenewalRequest($harness, $id, function () use ($session): Response {
            $session->save();

            return cookieRenewalPlain();
        });

        expect($response->cookies())->toBeEmpty();
    });
});
