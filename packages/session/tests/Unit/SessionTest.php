<?php

declare(strict_types=1);

use Marko\Session\Config\SessionConfig;
use Marko\Session\Contracts\SessionHandlerInterface;
use Marko\Session\Exceptions\InvalidSessionIdException;
use Marko\Session\Exceptions\SessionException;
use Marko\Session\Exceptions\SessionNotStartedException;
use Marko\Session\Session;
use Marko\Session\SessionIdGenerator;
use Marko\Testing\Fake\FakeConfigRepository;

/**
 * Builds the SessionConfig shared by the tests in this file.
 */
function createTestSessionConfig(
    int $lifetime = 120,
): SessionConfig {
    return new SessionConfig(new FakeConfigRepository([
        'session.driver' => 'array',
        'session.lifetime' => $lifetime,
        'session.expire_on_close' => false,
        'session.path' => '/tmp',
        'session.cookie.name' => 'PHPSESSID',
        'session.cookie.path' => '/',
        'session.cookie.domain' => '',
        'session.cookie.secure' => false,
        'session.cookie.httponly' => true,
        'session.cookie.samesite' => 'lax',
        'session.gc_probability' => 1,
        'session.gc_divisor' => 100,
    ]));
}

/**
 * An in-memory SessionHandlerInterface implementation used to drive a real
 * Session without touching the filesystem.
 */
function createInMemorySessionHandler(
    ?SessionIdGenerator $sessionIdGenerator = null,
): SessionHandlerInterface {
    return new class ($sessionIdGenerator ?? new SessionIdGenerator()) implements SessionHandlerInterface
    {
        public function __construct(
            private readonly SessionIdGenerator $sessionIdGenerator,
        ) {}

        /** @var array<string, string> */
        public array $written = [];

        /** @var array<int, string> */
        public array $calls = [];

        /**
         * Every handler method PHP invoked, in order.
         *
         * @var array<int, string>
         */
        public array $handlerCalls = [];

        public function open(
            string $path,
            string $name,
        ): bool {
            $this->handlerCalls[] = 'open';

            return true;
        }

        public function close(): bool
        {
            $this->handlerCalls[] = 'close';

            return true;
        }

        public function read(
            string $id,
        ): string|false {
            $this->handlerCalls[] = 'read';

            return $this->written[$id] ?? '';
        }

        public function write(
            string $id,
            string $data,
        ): bool {
            $this->handlerCalls[] = 'write';

            $this->calls[] = 'write';
            $this->written[$id] = $data;

            return true;
        }

        public function destroy(
            string $id,
        ): bool {
            $this->handlerCalls[] = 'destroy';

            unset($this->written[$id]);

            return true;
        }

        public function gc(
            int $max_lifetime,
        ): int|false {
            $this->handlerCalls[] = 'gc';

            return 0;
        }

        public function create_sid(): string
        {
            return $this->sessionIdGenerator->generate();
        }

        public function validateId(
            string $id,
        ): bool {
            $this->handlerCalls[] = 'validateId';

            return isset($this->written[$id]);
        }

        public function updateTimestamp(
            string $id,
            string $data,
        ): bool {
            $this->handlerCalls[] = 'updateTimestamp';

            $this->calls[] = 'updateTimestamp';

            return isset($this->written[$id]);
        }

        public function update(
            string $id,
            string $data,
        ): bool {
            $this->handlerCalls[] = 'update';

            $this->calls[] = 'update';

            if (!isset($this->written[$id])) {
                return false;
            }

            $this->written[$id] = $data;

            return true;
        }
    };
}

/**
 * An in-memory handler whose write() throws once $failWrites is switched on.
 */
function createWriteFailingSessionHandler(): SessionHandlerInterface
{
    return new class () implements SessionHandlerInterface
    {
        public bool $failWrites = false;

        /** @var array<string, string> */
        public array $written = [];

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
            return $this->written[$id] ?? '';
        }

        public function write(
            string $id,
            string $data,
        ): bool {
            if ($this->failWrites) {
                throw new RuntimeException('Session store is unavailable');
            }

            $this->written[$id] = $data;

            return true;
        }

        public function destroy(
            string $id,
        ): bool {
            unset($this->written[$id]);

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
            return isset($this->written[$id]);
        }

        public function updateTimestamp(
            string $id,
            string $data,
        ): bool {
            return isset($this->written[$id]);
        }

        public function update(
            string $id,
            string $data,
        ): bool {
            if ($this->failWrites) {
                throw new RuntimeException('Session store is unavailable');
            }

            if (!isset($this->written[$id])) {
                return false;
            }

            $this->written[$id] = $data;

            return true;
        }
    };
}

/**
 * Creates a Session with started=true via reflection so PHP session functions
 * are not required to drive the write-after-close behaviour.
 */
function createStartedSession(): Session
{
    $sessionConfig = createTestSessionConfig();
    $session = new Session(createInMemorySessionHandler(), $sessionConfig);

    // Use reflection to set started = true without triggering session_start()
    $reflection = new ReflectionProperty(Session::class, 'started');
    $reflection->setValue($session, true);

    return $session;
}

it('throws a loud session exception when set is called after save', function (): void {
    $session = createStartedSession();

    $session->save();

    expect(fn () => $session->set('key', 'value'))
        ->toThrow(SessionNotStartedException::class);
});

it('persists data written before save', function (): void {
    $session = createStartedSession();

    $session->set('key', 'value');

    expect($session->get('key'))->toBe('value');
});

it('disables sapi cookie emission when the session starts', function (): void {
    $session = new Session(createInMemorySessionHandler(), createTestSessionConfig());

    $session->start();

    try {
        expect(ini_get('session.use_cookies'))->toBe('0');
    } finally {
        $session->discard();
    }
});

it('sets session.gc_maxlifetime to the lifetime in whole seconds', function (): void {
    $shipped = require dirname(__DIR__, 2) . '/config/session.php';
    $session = new Session(
        createInMemorySessionHandler(),
        createTestSessionConfig(lifetime: $shipped['lifetime']),
    );

    $session->start();

    try {
        expect(ini_get('session.gc_maxlifetime'))->toBe('7200');
    } finally {
        $session->discard();
    }
});

it('sets session.gc_maxlifetime to 0 for a lifetime of 0', function (): void {
    $session = new Session(createInMemorySessionHandler(), createTestSessionConfig(lifetime: 0));

    $session->start();

    try {
        expect(ini_get('session.gc_maxlifetime'))->toBe('0');
    } finally {
        $session->discard();
    }
});

it('clears the session id when reset', function (): void {
    $session = createStartedSession();
    $idProperty = new ReflectionProperty(Session::class, 'id');
    $idProperty->setValue($session, 'abcdefghijklmnopqrstuvwxyz012345');

    $session->reset();

    expect($session->getId())->toBe('');
});

it('clears the session data when reset', function (): void {
    $session = createStartedSession();
    $session->set('key', 'value');

    $session->reset();

    $dataProperty = new ReflectionProperty(Session::class, 'data');

    expect($dataProperty->getValue($session))->toBeEmpty();
});

it('is not started after reset', function (): void {
    $session = createStartedSession();

    $session->reset();

    expect($session->started)->toBeFalse();
});

it('is not started after a save that throws', function (): void {
    $handler = createWriteFailingSessionHandler();
    $session = new Session($handler, createTestSessionConfig());
    $session->start();
    $session->set('user_id', 42);
    $handler->failWrites = true;

    try {
        expect(fn () => $session->save())->toThrow(RuntimeException::class, 'Session store is unavailable')
            ->and($session->started)->toBeFalse()
            ->and(session_status())->not->toBe(PHP_SESSION_ACTIVE);
    } finally {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_abort();
        }
    }
});

it('loads the next request\'s session after a failed save and reset', function (): void {
    $handler = createWriteFailingSessionHandler();
    $session = new Session($handler, createTestSessionConfig());

    // Request A stores a logged-in user
    $session->start();
    $idA = $session->getId();
    $session->set('user_id', 42);
    $session->save();
    $session->reset();

    // Request B fails to write
    $session->start();
    $session->set('cart', 'x');
    $handler->failWrites = true;

    try {
        $session->save();
    } catch (RuntimeException) {
        // expected: the store is down
    }

    $handler->failWrites = false;
    $session->reset();

    // Request C carries request A's cookie
    $session->setId($idA);
    $session->start();

    try {
        expect($session->get('user_id'))->toBe(42);
    } finally {
        $session->save();
    }
});

it('starts a fresh session after reset when the native session was left active', function (): void {
    $session = new Session(createInMemorySessionHandler(), createTestSessionConfig());
    $session->start();
    $session->reset();

    $session->start();

    try {
        expect($session->started)->toBeTrue()
            ->and($session->getId())->not->toBeEmpty();
    } finally {
        $session->discard();
    }
});

it('starts a fresh session when a second request arrives with no cookie', function (): void {
    $session = new Session(createInMemorySessionHandler(), createTestSessionConfig());

    // Request 1: an authenticated visitor
    $session->start();
    $firstRequestId = $session->getId();
    $session->set('user_id', 42);
    $session->save();

    // Worker resets state between requests
    $session->reset();

    // Request 2: an anonymous visitor with no session cookie — nothing calls setId()
    $session->start();

    try {
        expect($session->getId())->not->toBe($firstRequestId)
            ->and($session->get('user_id'))->toBeNull();
    } finally {
        $session->discard();
    }
});

it('resumes the same session when a second request arrives with the same cookie', function (): void {
    $session = new Session(createInMemorySessionHandler(), createTestSessionConfig());

    // Request 1: a visitor sets data and receives a session cookie
    $session->start();
    $firstRequestId = $session->getId();
    $session->set('user_id', 42);
    $session->save();

    // Worker resets state between requests
    $session->reset();

    // Request 2: the same visitor returns with the session cookie from request 1
    $session->setId($firstRequestId);
    $session->start();

    try {
        expect($session->getId())->toBe($firstRequestId)
            ->and($session->get('user_id'))->toBe(42);
    } finally {
        $session->save();
    }
});

describe('modification tracking', function (): void {
    it('reports an untouched started session as not modified', function (): void {
        $session = new Session(createInMemorySessionHandler(), createTestSessionConfig());
        $session->start();

        try {
            expect($session->isModified())->toBeFalse();
        } finally {
            $session->discard();
        }
    });

    it('reports a session that was only read as not modified', function (): void {
        $session = new Session(createInMemorySessionHandler(), createTestSessionConfig());
        $session->start();

        try {
            $session->get('user_id');
            $session->has('user_id');
            $session->flash()->peek('success');

            expect($session->isModified())->toBeFalse();
        } finally {
            $session->discard();
        }
    });

    it('reports the session modified after a value is set', function (): void {
        $session = new Session(createInMemorySessionHandler(), createTestSessionConfig());
        $session->start();

        try {
            $session->set('key', 'value');

            expect($session->isModified())->toBeTrue();
        } finally {
            $session->discard();
        }
    });

    it('reports the session modified after a flash message is added', function (): void {
        $session = new Session(createInMemorySessionHandler(), createTestSessionConfig());
        $session->start();

        try {
            $session->flash()->add('success', 'Saved');

            expect($session->isModified())->toBeTrue();
        } finally {
            $session->discard();
        }
    });

    it('reports the session modified after the id is regenerated', function (): void {
        $session = new Session(createInMemorySessionHandler(), createTestSessionConfig());
        $session->start();

        try {
            $session->regenerate();

            expect($session->isModified())->toBeTrue();
        } finally {
            $session->discard();
        }
    });

    it('reports a session that is not started as not modified', function (): void {
        $session = new Session(createInMemorySessionHandler(), createTestSessionConfig());

        expect($session->isModified())->toBeFalse();
    });
});

describe('discard', function (): void {
    it('does not write to the handler when the session is discarded', function (): void {
        $handler = createInMemorySessionHandler();
        $session = new Session($handler, createTestSessionConfig());
        $session->start();
        $session->set('key', 'value');

        $session->discard();

        expect($handler->written)->toBeEmpty()
            ->and($session->started)->toBeFalse();
    });

    it('writes to the handler when the session is saved', function (): void {
        $handler = createInMemorySessionHandler();
        $session = new Session($handler, createTestSessionConfig());
        $session->start();
        $session->set('key', 'value');

        $session->save();

        expect($handler->written)->toHaveKey($session->getId());
    });

    it('can start a fresh session after a discard in the same process', function (): void {
        $session = new Session(createInMemorySessionHandler(), createTestSessionConfig());
        $session->start();
        $session->discard();
        $session->reset();

        $session->start();

        try {
            expect($session->started)->toBeTrue();
        } finally {
            $session->discard();
        }
    });

    it('does nothing when discarding a session that is not started', function (): void {
        $session = new Session(createInMemorySessionHandler(), createTestSessionConfig());

        $session->discard();

        expect($session->started)->toBeFalse();
    });
});

describe('strict session ids', function (): void {
    it('enables lazy writes so unchanged sessions are not rewritten', function (): void {
        $previous = ini_get('session.lazy_write');
        ini_set('session.lazy_write', '0');
        $session = new Session(createInMemorySessionHandler(), createTestSessionConfig());

        try {
            $session->start();

            expect(ini_get('session.lazy_write'))->toBe('1');
        } finally {
            $session->discard();
            ini_set('session.lazy_write', (string) $previous);
        }
    });

    it('requires session handlers to validate ids and update timestamps', function (): void {
        expect(is_subclass_of(SessionHandlerInterface::class, SessionUpdateTimestampHandlerInterface::class))
            ->toBeTrue();
    });

    it('requires session handlers to implement PHP\'s SessionIdInterface', function (): void {
        expect(is_subclass_of(SessionHandlerInterface::class, SessionIdInterface::class))
            ->toBeTrue();
    });

    it(
        'throws a loud error when the handler creates a session id in the wrong format on start',
        function (): void {
            $handler = createInMemorySessionHandler(createSequencedSessionIdGenerator([str_repeat('x', 26)]));
            $session = new Session($handler, createTestSessionConfig());

            $thrown = catchSessionException(fn () => $session->start());

            expect($thrown)->toBeInstanceOf(SessionException::class)
                ->and($thrown->getMessage())->toBe('The session handler created a session id in an invalid format')
                ->and($thrown->getContext())->toContain($handler::class)
                ->toContain('26')
                ->not->toContain(str_repeat('x', 26))
                ->and($thrown->getSuggestion())->toContain('create_sid()')
                ->toContain('SessionIdGenerator')
                ->and($session->started)->toBeFalse()
                ->and(session_status())->toBe(PHP_SESSION_NONE);
        },
    );

    it(
        'throws a loud error when the handler creates a session id in the wrong format on regenerate',
        function (): void {
            $handler = createInMemorySessionHandler(
                createSequencedSessionIdGenerator([str_repeat('a', 32), str_repeat('x', 26)]),
            );
            $session = new Session($handler, createTestSessionConfig());
            $session->start();

            $thrown = catchSessionException(fn () => $session->regenerate());

            expect($thrown)->toBeInstanceOf(SessionException::class)
                ->and($thrown->getMessage())->toBe('The session handler created a session id in an invalid format')
                ->and($thrown->getContext())->toContain($handler::class)
                ->toContain('26')
                ->not->toContain(str_repeat('x', 26))
                ->and($thrown->getSuggestion())->toContain('create_sid()')
                ->and($session->started)->toBeFalse()
                ->and(session_status())->toBe(PHP_SESSION_NONE);
        },
    );

    it('discards a well-formed session id the handler does not know and starts with a fresh id', function (): void {
        $handler = createInMemorySessionHandler();
        $session = new Session($handler, createTestSessionConfig());
        $unknownId = str_repeat('a', 40);

        $session->setId($unknownId);
        $session->start();

        try {
            expect($session->getId())->not->toBe($unknownId)
                ->and($session->getId())->not->toBeEmpty()
                ->and($session->isModified())->toBeFalse()
                ->and($handler->written)->not->toHaveKey($unknownId);
        } finally {
            $session->discard();
        }
    });

    it('resumes a session id the handler knows', function (): void {
        $handler = createInMemorySessionHandler();
        $knownId = str_repeat('b', 40);
        $handler->written[$knownId] = serialize(['user_id' => 42]);
        $session = new Session($handler, createTestSessionConfig());

        $session->setId($knownId);
        $session->start();

        try {
            expect($session->getId())->toBe($knownId)
                ->and($session->get('user_id'))->toBe(42);
        } finally {
            $session->discard();
        }
    });

    it(
        'refreshes the timestamp instead of rewriting the payload when a resumed session is saved unchanged',
        function (): void {
            $handler = createInMemorySessionHandler();
            $knownId = str_repeat('c', 40);
            $handler->written[$knownId] = serialize(['user_id' => 42]);
            $session = new Session($handler, createTestSessionConfig());

            $session->setId($knownId);
            $session->start();
            $session->get('user_id');
            $session->save();

            expect($handler->calls)->toBe(['updateTimestamp'])
                ->and($handler->written[$knownId])->toBe(serialize(['user_id' => 42]));
        },
    );

    it(
        'writes the payload under the new id when a resumed session is regenerated without other changes',
        function (): void {
            $handler = createInMemorySessionHandler();
            $knownId = str_repeat('d', 40);
            $handler->written[$knownId] = serialize(['user_id' => 42]);
            $session = new Session($handler, createTestSessionConfig());

            $session->setId($knownId);
            $session->start();
            $session->regenerate();
            $newId = $session->getId();
            $session->save();

            expect($newId)->not->toBe($knownId)
                ->and($handler->written)->not->toHaveKey($knownId)
                ->and($handler->written[$newId] ?? null)->toBe(serialize(['user_id' => 42]));
        },
    );

    it('does not include the rejected session id in the invalid session id exception', function (): void {
        $session = new Session(createInMemorySessionHandler(), createTestSessionConfig());
        $tamperedId = 'attacker<script>chosen';

        $thrown = catchInvalidSessionId(fn () => $session->setId($tamperedId));

        expect($thrown)->toBeInstanceOf(InvalidSessionIdException::class)
            ->and($thrown->getMessage())->not->toContain($tamperedId)
            ->and($thrown->getContext())->not->toContain($tamperedId);
    });
});

describe('lazy start', function (): void {
    it('is not available before it is armed or started', function (): void {
        $session = new Session(createInMemorySessionHandler(), createTestSessionConfig());

        expect($session->isAvailable())->toBeFalse()
            ->and($session->started)->toBeFalse();
    });

    it('is available but not started after arm', function (): void {
        $session = new Session(createInMemorySessionHandler(), createTestSessionConfig());

        $session->arm();

        expect($session->isAvailable())->toBeTrue()
            ->and($session->started)->toBeFalse();
    });

    it('makes no handler call when armed', function (): void {
        $handler = createInMemorySessionHandler();
        $session = new Session($handler, createTestSessionConfig());

        $session->arm();
        $session->discard();

        expect($handler->handlerCalls)->toBeEmpty();
    });

    it('starts on first get when armed', function (): void {
        $handler = createInMemorySessionHandler();
        $session = new Session($handler, createTestSessionConfig());
        $session->arm();

        try {
            expect($session->get('missing', 'default'))->toBe('default')
                ->and($session->started)->toBeTrue()
                ->and($handler->handlerCalls)->toContain('read');
        } finally {
            $session->discard();
        }
    });

    it('starts on first set when armed', function (): void {
        $session = new Session(createInMemorySessionHandler(), createTestSessionConfig());
        $session->arm();

        try {
            $session->set('key', 'value');

            expect($session->started)->toBeTrue()
                ->and($session->isModified())->toBeTrue()
                ->and($session->get('key'))->toBe('value');
        } finally {
            $session->discard();
        }
    });

    it('starts on first flash access when armed', function (): void {
        $session = new Session(createInMemorySessionHandler(), createTestSessionConfig());
        $session->arm();

        try {
            $session->flash()->add('success', 'Saved');

            expect($session->started)->toBeTrue()
                ->and($session->isModified())->toBeTrue();
        } finally {
            $session->discard();
        }
    });

    it('still throws SessionNotStartedException when accessed without being armed', function (): void {
        $handler = createInMemorySessionHandler();
        $session = new Session($handler, createTestSessionConfig());

        expect(fn () => $session->get('key'))->toThrow(SessionNotStartedException::class)
            ->and(fn () => $session->flash())->toThrow(SessionNotStartedException::class)
            ->and($handler->handlerCalls)->toBeEmpty();
    });

    it('is no longer available after an armed session is saved', function (): void {
        $session = new Session(createInMemorySessionHandler(), createTestSessionConfig());
        $session->arm();

        $session->save();

        expect($session->isAvailable())->toBeFalse()
            ->and(fn () => $session->get('key'))->toThrow(SessionNotStartedException::class);
    });

    it('is no longer available after an armed session is discarded', function (): void {
        $session = new Session(createInMemorySessionHandler(), createTestSessionConfig());
        $session->arm();

        $session->discard();

        expect($session->isAvailable())->toBeFalse()
            ->and(fn () => $session->get('key'))->toThrow(SessionNotStartedException::class);
    });

    it('clears the armed state on reset', function (): void {
        $session = new Session(createInMemorySessionHandler(), createTestSessionConfig());
        $session->arm();

        $session->reset();

        expect($session->isAvailable())->toBeFalse()
            ->and(fn () => $session->get('key'))->toThrow(SessionNotStartedException::class);
    });

    it('is no longer available after a lazily started session is saved', function (): void {
        $session = new Session(createInMemorySessionHandler(), createTestSessionConfig());
        $session->arm();
        $session->set('key', 'value');

        $session->save();

        expect($session->isAvailable())->toBeFalse()
            ->and(fn () => $session->get('key'))->toThrow(SessionNotStartedException::class);
    });

    it('is no longer available after a lazily started session is destroyed', function (): void {
        $session = new Session(createInMemorySessionHandler(), createTestSessionConfig());
        $session->arm();
        $session->set('key', 'value');

        $session->destroy();

        expect($session->isAvailable())->toBeFalse()
            ->and($session->started)->toBeFalse();
    });

    it('disarms without a handler call when destroyed while armed but not started', function (): void {
        $handler = createInMemorySessionHandler();
        $session = new Session($handler, createTestSessionConfig());
        $session->arm();

        $session->destroy();

        expect($session->isAvailable())->toBeFalse()
            ->and($handler->handlerCalls)->toBeEmpty();
    });

    it('returns an empty id without starting when armed', function (): void {
        $handler = createInMemorySessionHandler();
        $session = new Session($handler, createTestSessionConfig());
        $session->arm();

        expect($session->getId())->toBe('')
            ->and($session->started)->toBeFalse()
            ->and($handler->handlerCalls)->toBeEmpty();
    });
});

describe('legacy php-format sessions', function (): void {
    it('reads a session stored in the legacy php format', function (): void {
        $handler = createInMemorySessionHandler();
        $storedId = str_repeat('b', 40);
        $handler->written[$storedId] = 'user_id|i:42;';
        $session = new Session($handler, createTestSessionConfig());

        try {
            $session->setId($storedId);
            $session->start();

            expect($session->getId())->toBe($storedId)
                ->and($session->get('user_id'))->toBe(42);
        } finally {
            $session->discard();
        }
    });

    it('reads a legacy session whose string values contain a pipe, quotes and nested arrays', function (): void {
        $handler = createInMemorySessionHandler();
        $storedId = str_repeat('b', 40);
        $cart = ['items' => [['sku' => 'a|b', 'note' => 'say "hi";'], ['sku' => 'c}', 'price' => 1.5]], 'ok' => true];
        $handler->written[$storedId] = 'name|' . serialize('x|y"z;{') . 'cart|' . serialize($cart) . 'none|N;';
        $session = new Session($handler, createTestSessionConfig());

        try {
            $session->setId($storedId);
            $session->start();

            expect($session->get('name'))->toBe('x|y"z;{')
                ->and($session->get('cart'))->toBe($cart)
                ->and($session->has('none'))->toBeTrue()
                ->and($session->get('none'))->toBeNull();
        } finally {
            $session->discard();
        }
    });

    it('reads an empty legacy payload as an empty session', function (): void {
        $handler = createInMemorySessionHandler();
        $storedId = str_repeat('b', 40);
        $handler->written[$storedId] = '';
        $session = new Session($handler, createTestSessionConfig());

        try {
            $session->setId($storedId);
            $session->start();

            expect($session->getId())->toBe($storedId)
                ->and($session->all())->toBeEmpty();
        } finally {
            $session->discard();
        }
    });

    it('rewrites a legacy php-format session in php_serialize format on save', function (): void {
        $handler = createInMemorySessionHandler();
        $storedId = str_repeat('b', 40);
        $handler->written[$storedId] = 'user_id|i:42;';
        $session = new Session($handler, createTestSessionConfig());
        $session->setId($storedId);
        $session->start();
        $session->set('added', 'yes');
        $session->save();

        expect($handler->written[$storedId])->toBe(serialize(['user_id' => 42, 'added' => 'yes']));
    });

    it('rewrites a legacy session even when the request changes nothing (lazy_write)', function (): void {
        $handler = createInMemorySessionHandler();
        $storedId = str_repeat('b', 40);
        $handler->written[$storedId] = 'user_id|i:42;';
        $session = new Session($handler, createTestSessionConfig());
        $session->setId($storedId);
        $session->start();
        $session->save();

        expect($handler->written[$storedId])->toBe(serialize(['user_id' => 42]))
            ->and($handler->calls)->toBe(['update']);
    });

    it('passes a php_serialize payload through without converting it', function (): void {
        $handler = createInMemorySessionHandler();
        $storedId = str_repeat('b', 40);
        $payload = serialize(['user_id' => 42]);
        $handler->written[$storedId] = $payload;
        $session = new Session($handler, createTestSessionConfig());
        $session->setId($storedId);
        $session->start();
        $session->save();

        expect($handler->written[$storedId])->toBe($payload)
            ->and($handler->calls)->toBe(['updateTimestamp']);
    });

    it('leaves an undecodable payload unchanged so session start fails loudly', function (): void {
        $handler = createInMemorySessionHandler();
        $storedId = str_repeat('b', 40);
        $handler->written[$storedId] = 'not a session payload';
        $session = new Session($handler, createTestSessionConfig());
        $session->setId($storedId);
        set_error_handler(static fn (): bool => true);

        try {
            expect(fn () => $session->start())->toThrow(SessionException::class);
        } finally {
            restore_error_handler();
            $session->discard();
        }
    });
});

describe('destroyed sessions', function (): void {
    it('does not store a resumed session again after another request destroyed it', function (): void {
        $handler = createInMemorySessionHandler();
        $storedId = str_repeat('b', 40);
        $handler->written[$storedId] = serialize(['user_id' => 42]);
        $session = new Session($handler, createTestSessionConfig());
        $session->setId($storedId);
        $session->start();
        $session->set('added', 'yes');
        $handler->destroy($storedId);
        $session->save();

        expect($handler->written)->toBeEmpty()
            ->and($handler->calls)->toBe(['update']);
    });

    it(
        'does not store the old id again when regenerate keeps the old session and another request destroyed it',
        function (): void {
            $handler = createInMemorySessionHandler();
            $storedId = str_repeat('b', 40);
            $handler->written[$storedId] = 'user_id|i:42;';
            $session = new Session($handler, createTestSessionConfig());
            $session->setId($storedId);
            $session->start();
            $handler->destroy($storedId);
            $session->regenerate(false);
            $newId = $session->getId();
            $session->save();

            expect($newId)->not->toBe($storedId)
                ->and(array_keys($handler->written))->toBe([$newId]);
        },
    );

    it(
        'does not store a converted legacy payload again after another request destroyed the session',
        function (): void {
            $handler = createInMemorySessionHandler();
            $storedId = str_repeat('b', 40);
            $handler->written[$storedId] = 'user_id|i:42;';
            $session = new Session($handler, createTestSessionConfig());
            $session->setId($storedId);
            $session->start();
            $handler->destroy($storedId);
            $session->save();

            expect($handler->written)->toBeEmpty();
        },
    );
});

describe('strict mode', function (): void {
    it('throws when session.use_strict_mode cannot be turned on', function (): void {
        $previous = ini_get('session.use_strict_mode');
        ini_set('session.use_strict_mode', '0');
        $GLOBALS['sessionIniSetFailFor'] = 'session.use_strict_mode';
        $handler = createInMemorySessionHandler();
        $session = new Session($handler, createTestSessionConfig());

        try {
            $exception = catchSessionException(fn () => $session->start());

            expect($exception)->toBeInstanceOf(SessionException::class)
                ->and($exception?->getMessage())->toBe('Could not turn on strict session ids')
                ->and($exception?->getContext())->toContain('session.use_strict_mode')
                ->and($exception?->getSuggestion())->toContain('php_admin_value')
                ->and($session->started)->toBeFalse()
                ->and(session_status())->toBe(PHP_SESSION_NONE)
                ->and($handler->handlerCalls)->toBeEmpty();
        } finally {
            unset($GLOBALS['sessionIniSetFailFor']);
            $session->discard();
            ini_set('session.use_strict_mode', (string) $previous);
        }
    });
});

describe('serializer pin', function (): void {
    it('keeps a session key containing a pipe', function (): void {
        $handler = createInMemorySessionHandler();
        $first = new Session($handler, createTestSessionConfig());
        $first->start();
        $first->set('a|b', 'value');
        $first->set('other', 'kept');
        $first->save();
        $second = new Session($handler, createTestSessionConfig());

        try {
            $second->setId($first->getId());
            $second->start();

            expect($second->get('a|b'))->toBe('value')
                ->and($second->get('other'))->toBe('kept');
        } finally {
            $second->discard();
        }
    });

    it('keeps numeric session keys', function (): void {
        $handler = createInMemorySessionHandler();
        $first = new Session($handler, createTestSessionConfig());
        $first->start();
        $first->set('5', 'five');
        $first->save();
        $second = new Session($handler, createTestSessionConfig());

        try {
            $second->setId($first->getId());
            $second->start();

            expect($second->get('5'))->toBe('five');
        } finally {
            $second->discard();
        }
    });

    it(
        'pins session.serialize_handler to php_serialize',
        function (): void {
            $previous = ini_get('session.serialize_handler');
            ini_set('session.serialize_handler', 'php');
            $session = new Session(createInMemorySessionHandler(), createTestSessionConfig());

            try {
                $session->start();

                expect(ini_get('session.serialize_handler'))->toBe('php_serialize');
            } finally {
                $session->discard();
                ini_set('session.serialize_handler', (string) $previous);
            }
        },
    )->issue(767);

    it('reads a php_serialize stored payload after the serializer ini was switched to php', function (): void {
        $previous = ini_get('session.serialize_handler');
        $handler = createInMemorySessionHandler();
        $storedId = str_repeat('b', 40);
        $handler->written[$storedId] = serialize(['user_id' => 42]);
        ini_set('session.serialize_handler', 'php');
        $session = new Session($handler, createTestSessionConfig());

        try {
            $session->setId($storedId);
            $session->start();

            expect($session->getId())->toBe($storedId)
                ->and($session->get('user_id'))->toBe(42);
        } finally {
            $session->discard();
            ini_set('session.serialize_handler', (string) $previous);
        }
    })->issue(767);

    it('re-pins the serializer on a second start in the same process after the ini was switched', function (): void {
        $previous = ini_get('session.serialize_handler');
        $session = new Session(createInMemorySessionHandler(), createTestSessionConfig());

        try {
            $session->start();
            $session->discard();
            $session->reset();
            ini_set('session.serialize_handler', 'php');
            $session->start();

            expect(ini_get('session.serialize_handler'))->toBe('php_serialize');
        } finally {
            $session->discard();
            ini_set('session.serialize_handler', (string) $previous);
        }
    })->issue(767);

    it('throws a loud session exception when the serializer cannot be pinned', function (): void {
        $previous = ini_get('session.serialize_handler');
        ini_set('session.serialize_handler', 'php');
        $GLOBALS['sessionIniSetFailFor'] = 'session.serialize_handler';
        $session = new Session(createInMemorySessionHandler(), createTestSessionConfig());

        try {
            $exception = null;

            try {
                $session->start();
            } catch (SessionException $caught) {
                $exception = $caught;
            }

            expect($exception)->toBeInstanceOf(SessionException::class)
                ->and($exception?->getMessage())->toBe('Could not pin the session serializer')
                ->and($exception?->getContext())->toContain('session.serialize_handler')
                ->toContain('php')
                ->toContain("'php_serialize'")
                ->and($exception?->getSuggestion())->toContain('php_admin_value');
        } finally {
            unset($GLOBALS['sessionIniSetFailFor']);
            $session->discard();
            ini_set('session.serialize_handler', (string) $previous);
        }
    })->issue(767);

    it('does not start the session when the serializer cannot be pinned', function (): void {
        $previous = ini_get('session.serialize_handler');
        ini_set('session.serialize_handler', 'php');
        $GLOBALS['sessionIniSetFailFor'] = 'session.serialize_handler';
        $handler = createInMemorySessionHandler();
        $session = new Session($handler, createTestSessionConfig());

        try {
            try {
                $session->start();
            } catch (SessionException) {
                // asserted below through the session state
            }

            expect($session->started)->toBeFalse()
                ->and(session_status())->toBe(PHP_SESSION_NONE)
                ->and($handler->handlerCalls)->toBeEmpty();
        } finally {
            unset($GLOBALS['sessionIniSetFailFor']);
            $session->discard();
            ini_set('session.serialize_handler', (string) $previous);
        }
    })->issue(767);
});

/**
 * @param array<int, string> $ids
 */
function createSequencedSessionIdGenerator(
    array $ids,
): SessionIdGenerator {
    return new readonly class ($ids) extends SessionIdGenerator
    {
        private ArrayIterator $ids;

        public function __construct(
            array $ids,
        ) {
            $this->ids = new ArrayIterator($ids);
        }

        public function generate(): string
        {
            $id = $this->ids->current();
            $this->ids->next();

            return $id;
        }
    };
}

function catchSessionException(
    Closure $callback,
): ?SessionException {
    try {
        $callback();
    } catch (SessionException $exception) {
        return $exception;
    }

    return null;
}

describe('save result', function (): void {
    it(
        'returns true from save when nothing was lost',
        function (string $case): void {
            $handler = createInMemorySessionHandler();
            $storedId = str_repeat('b', 40);
            $handler->written[$storedId] = serialize(['user_id' => 42]);
            $session = new Session($handler, createTestSessionConfig());

            if ($case === 'new') {
                $session->start();
                $session->set('key', 'value');
            }

            if (
                $case === 'resumed'
                || $case === 'regenerated'
            ) {
                $session->setId($storedId);
                $session->start();
            }

            if ($case === 'regenerated') {
                $session->regenerate();
            }

            expect($session->save())->toBeTrue();
        },
    )->with(['not started', 'new', 'resumed', 'regenerated']);

    it('returns false from save when another request destroyed the session', function (): void {
        $handler = createInMemorySessionHandler();
        $storedId = str_repeat('b', 40);
        $handler->written[$storedId] = serialize(['user_id' => 42]);
        $session = new Session($handler, createTestSessionConfig());
        $session->setId($storedId);
        $session->start();
        $session->set('added', 'yes');
        $handler->destroy($storedId);

        expect($session->save())->toBeFalse();
    });
});

function catchInvalidSessionId(
    Closure $callback,
): ?InvalidSessionIdException {
    try {
        $callback();
    } catch (InvalidSessionIdException $exception) {
        return $exception;
    }

    return null;
}
