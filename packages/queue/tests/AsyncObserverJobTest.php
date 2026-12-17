<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Exceptions\BindingException;
use Marko\Core\Support\ErrorCapture;
use Marko\Encryption\Config\EncryptionConfig;
use Marko\Queue\AsyncObserverJob;
use Marko\Queue\Exceptions\SerializationException;
use Marko\Queue\Job;
use Marko\Queue\JobEnvelope;
use Marko\Queue\JobRunner;
use Marko\Queue\Tests\Fixtures\StoredAsyncObserver;
use Marko\Queue\Tests\Fixtures\StoredAsyncObserverJobPayloads;
use Marko\Queue\Tests\Fixtures\StoredObserverEvent;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeEventDispatcher;

beforeEach(function (): void {
    StoredAsyncObserver::$handled = [];
});

/**
 * @param list<string> $previousKeys
 */
function createAsyncObserverJobEnvelope(
    string $key = 'test-key-for-async-observer',
    array $previousKeys = [],
): JobEnvelope {
    return new JobEnvelope(
        new EncryptionConfig(
            new FakeConfigRepository(['encryption.key' => $key, 'encryption.previous_keys' => $previousKeys]),
        ),
    );
}

class AsyncObserverJobFailingObserver
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function handle(
        object $event,
    ): never {
        throw new RuntimeException('observer failed');
    }
}

function createAsyncObserverJobContainer(
    object $observer,
    JobEnvelope $envelope,
): Container {
    $container = new Container();
    $container->instance(ContainerInterface::class, $container);
    $container->instance(JobEnvelope::class, $envelope);
    $container->instance($observer::class, $observer);

    return $container;
}

describe('AsyncObserverJob', function (): void {
    it('resolves the observer from the container it is given', function (): void {
        $envelope = createAsyncObserverJobEnvelope();
        $capture = (object) ['event' => null];

        $observer = new readonly class ($capture)
        {
            public function __construct(
                private object $capture,
            ) {}

            /** @noinspection PhpUnused - Invoked via reflection */
            public function handle(
                object $event,
            ): void {
                $this->capture->event = $event;
            }
        };

        $event = new stdClass();
        $event->value = 'resolved-from-container';

        $job = new AsyncObserverJob(
            observerClass: $observer::class,
            eventData: $envelope->wrap(serialize($event)),
        );

        $job->handle(createAsyncObserverJobContainer($observer, $envelope), $envelope);

        expect($capture->event)->toEqual($event);
    });

    it('runs an async observer whose event was signed with a previous key', function (): void {
        $oldKey = base64_encode(str_repeat('o', 32));
        $newKey = base64_encode(str_repeat('n', 32));
        $capture = (object) ['event' => null];

        $observer = new readonly class ($capture)
        {
            public function __construct(
                private object $capture,
            ) {}

            /** @noinspection PhpUnused - Invoked via reflection */
            public function handle(
                object $event,
            ): void {
                $this->capture->event = $event;
            }
        };

        $event = new stdClass();
        $event->value = 'dispatched before the rotation';
        $job = new AsyncObserverJob(
            observerClass: $observer::class,
            eventData: createAsyncObserverJobEnvelope($oldKey)->wrap(serialize($event)),
        );
        $rotated = createAsyncObserverJobEnvelope($newKey, [$oldKey]);

        // As after a release or a retry: the stored job is read with the new key, so is the event data inside it
        $stored = unserialize($rotated->verifyAndUnwrap($rotated->wrap($job->serialize())));
        $stored->handle(createAsyncObserverJobContainer($observer, $rotated), $rotated);

        expect($capture->event)->toEqual($event);
    });

    it('refuses event data that is not signed', function (): void {
        $envelope = createAsyncObserverJobEnvelope();
        $capture = (object) ['called' => false];

        $observer = new readonly class ($capture)
        {
            public function __construct(
                private object $capture,
            ) {}

            /** @noinspection PhpUnused - Invoked via reflection */
            public function handle(
                object $event,
            ): void {
                $this->capture->called = true;
            }
        };

        $job = new AsyncObserverJob(
            observerClass: $observer::class,
            eventData: serialize(new stdClass()),
        );

        expect(fn () => $job->handle(createAsyncObserverJobContainer($observer, $envelope), $envelope))
            ->toThrow(SerializationException::class)
            ->and($capture->called)->toBeFalse();
    });

    it('holds no container and no envelope after a run that failed', function (): void {
        $envelope = createAsyncObserverJobEnvelope();
        $observer = new AsyncObserverJobFailingObserver();
        $job = new AsyncObserverJob(
            observerClass: AsyncObserverJobFailingObserver::class,
            eventData: $envelope->wrap(serialize(new stdClass())),
        );
        $runner = new JobRunner(
            createAsyncObserverJobContainer($observer, $envelope),
            new FakeEventDispatcher(),
        );

        expect(fn () => $runner->run($job, 'default'))->toThrow(RuntimeException::class, 'observer failed')
            ->and($job->serialize())->not->toContain('container')
            ->not->toContain('jobEnvelope');
    });

    it('loads and runs an async observer job stored by 0.16 without a notice', function (): void {
        $envelope = new JobEnvelope(new EncryptionConfig(new FakeConfigRepository([
            'encryption.key' => StoredAsyncObserverJobPayloads::ENCRYPTION_KEY,
            'encryption.previous_keys' => [],
        ])));
        $container = new Container();
        $container->instance(ContainerInterface::class, $container);
        $container->instance(JobEnvelope::class, $envelope);
        $runner = new JobRunner($container, new FakeEventDispatcher());
        $serializedJob = $envelope->verifyAndUnwrap(StoredAsyncObserverJobPayloads::STORED);

        $job = ErrorCapture::run(
            $loadNotices,
            fn (): AsyncObserverJob => AsyncObserverJob::unserialize($serializedJob),
        );
        ErrorCapture::run($runNotices, fn () => $runner->run($job, 'default'));

        expect($loadNotices)->toBeNull()
            ->and($runNotices)->toBeNull()
            ->and($job->id)->toBe(StoredAsyncObserverJobPayloads::ID)
            ->and($job->attempts)->toBe(2)
            ->and(StoredAsyncObserver::$handled)->toEqual([new StoredObserverEvent('order-42')]);
    });

    it('extends Job', function (): void {
        $reflection = new ReflectionClass(AsyncObserverJob::class);

        expect($reflection->isSubclassOf(Job::class))->toBeTrue();
    });

    it('stores observer class', function (): void {
        $job = new AsyncObserverJob(
            observerClass: 'App\Observers\EmailNotificationObserver',
            eventData: serialize(['test' => 'data']),
        );

        expect($job->observerClass)->toBe('App\Observers\EmailNotificationObserver');
    });

    it('stores serialized event', function (): void {
        $eventData = serialize(['user_id' => 123, 'action' => 'created']);

        $job = new AsyncObserverJob(
            observerClass: 'App\Observers\AuditObserver',
            eventData: $eventData,
        );

        expect($job->eventData)->toBe($eventData);
    });

    it('handle executes observer', function (): void {
        $capture = (object) ['called' => false, 'event' => null];

        $observer = new readonly class ($capture)
        {
            public function __construct(
                private object $capture,
            ) {}

            public function handle(
                object $event,
            ): void {
                $this->capture->called = true;
                $this->capture->event = $event;
            }
        };

        $envelope = createAsyncObserverJobEnvelope();
        $event = new stdClass();
        $event->type = 'user.created';
        $event->userId = 42;

        $job = new AsyncObserverJob(
            observerClass: $observer::class,
            eventData: $envelope->wrap(serialize($event)),
        );

        $job->handle(createAsyncObserverJobContainer($observer, $envelope), $envelope);

        expect($capture->called)->toBeTrue()
            ->and($capture->event)->toBeInstanceOf(stdClass::class)
            ->and($capture->event->type)->toBe('user.created')
            ->and($capture->event->userId)->toBe(42);
    });

    it('serializes and unserializes correctly', function (): void {
        $job = new AsyncObserverJob(
            observerClass: 'App\Observers\TestObserver',
            eventData: serialize(['test' => 'value']),
        );
        $job->setId('async-123');
        $job->incrementAttempts();

        $serialized = $job->serialize();
        $unserialized = AsyncObserverJob::unserialize($serialized);

        expect($unserialized)->toBeInstanceOf(AsyncObserverJob::class)
            ->and($unserialized->observerClass)->toBe('App\Observers\TestObserver')
            ->and($unserialized->eventData)->toBe(serialize(['test' => 'value']))
            ->and($unserialized->id)->toBe('async-123')
            ->and($unserialized->attempts)->toBe(1);
    });

    it('verifies the envelope before unserializing AsyncObserverJob event data', function (): void {
        $envelope = createAsyncObserverJobEnvelope();
        $capture = (object) ['called' => false, 'event' => null];

        $observer = new readonly class ($capture)
        {
            public function __construct(
                private object $capture,
            ) {}

            public function handle(
                object $event,
            ): void {
                $this->capture->called = true;
                $this->capture->event = $event;
            }
        };

        $event = new stdClass();
        $event->type = 'user.signed_up';
        $event->userId = 99;

        $job = new AsyncObserverJob(
            observerClass: $observer::class,
            eventData: $envelope->wrap(serialize($event)),
        );

        $job->handle(createAsyncObserverJobContainer($observer, $envelope), $envelope);

        expect($capture->called)->toBeTrue()
            ->and($capture->event->type)->toBe('user.signed_up')
            ->and($capture->event->userId)->toBe(99);
    });

    it('throws SerializationException when AsyncObserverJob event data is tampered', function (): void {
        $envelope = createAsyncObserverJobEnvelope();

        $fakeHmac = str_repeat('c', 64);
        $tamperedEventData = $fakeHmac . '.O:8:"EvilObj":0:{}';

        $observer = new readonly class ()
        {
            /** @noinspection PhpUnused - Invoked via reflection */
            public function handle(object $event): void {}
        };

        $job = new AsyncObserverJob(
            observerClass: $observer::class,
            eventData: $tamperedEventData,
        );

        expect(fn () => $job->handle(createAsyncObserverJobContainer($observer, $envelope), $envelope))
            ->toThrow(SerializationException::class);
    });

    it(
        'resolves the observer from the container and calls handle() with the deserialized event when the async observer job is processed',
        function (): void {
            $capture = (object) ['called' => false, 'event' => null];

            $observer = new readonly class ($capture)
            {
                public function __construct(
                    private object $capture,
                ) {}

                public function handle(
                    object $event,
                ): void {
                    $this->capture->called = true;
                    $this->capture->event = $event;
                }
            };

            $envelope = createAsyncObserverJobEnvelope();
            $event = new stdClass();
            $event->value = 'resolved-from-container';

            $job = new AsyncObserverJob(
                observerClass: $observer::class,
                eventData: $envelope->wrap(serialize($event)),
            );

            $job->handle(createAsyncObserverJobContainer($observer, $envelope), $envelope);

            expect($capture->called)->toBeTrue()
                ->and($capture->event->value)->toBe('resolved-from-container');
        },
    );

    it(
        'no longer silently does nothing when handle() is called (it resolves and invokes the observer using the injected container)',
        function (): void {
            $capture = (object) ['called' => false];

            $observer = new readonly class ($capture)
            {
                public function __construct(
                    private object $capture,
                ) {}

                public function handle(
                    object $event,
                ): void {
                    $this->capture->called = true;
                }
            };

            $envelope = createAsyncObserverJobEnvelope();
            $event = new stdClass();

            $job = new AsyncObserverJob(
                observerClass: $observer::class,
                eventData: $envelope->wrap(serialize($event)),
            );

            $job->handle(createAsyncObserverJobContainer($observer, $envelope), $envelope);

            expect($capture->called)->toBeTrue();
        },
    );

    it('surfaces a loud error when the observer class cannot be resolved (no silent swallow)', function (): void {
        $envelope = createAsyncObserverJobEnvelope();
        $container = new Container();
        $container->instance(ContainerInterface::class, $container);
        $container->instance(JobEnvelope::class, $envelope);

        $job = new AsyncObserverJob(
            observerClass: 'NonExistentObserver',
            eventData: $envelope->wrap(serialize(new stdClass())),
        );

        expect(fn () => $job->handle($container, $envelope))
            ->toThrow(BindingException::class, 'NonExistentObserver');
    });

    it(
        'survives a serialize round trip with its observer class',
        function (): void {
            $observer = new readonly class ()
            {
                /** @noinspection PhpUnused - Invoked via reflection */
                public function handle(object $event): void {}
            };

            $job = new AsyncObserverJob(
                observerClass: $observer::class,
                eventData: serialize(new stdClass()),
            );

            $serialized = $job->serialize();
            $unserialized = AsyncObserverJob::unserialize($serialized);

            expect($unserialized)->toBeInstanceOf(AsyncObserverJob::class)
                ->and($unserialized->observerClass)->toBe($observer::class);
        },
    );
});
