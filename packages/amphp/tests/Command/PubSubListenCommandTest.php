<?php

declare(strict_types=1);

use function Amp\delay;

use Amp\Pipeline\Queue;
use Amp\Redis\RedisSubscription as AmphpRedisSubscription;
use Marko\Amphp\AmphpConfig;
use Marko\Amphp\Command\MessageHandlerInterface;
use Marko\Amphp\Command\PubSubListenCommand;
use Marko\Amphp\EventLoopRunner;
use Marko\Amphp\Exceptions\AmphpException;
use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandInterface;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\PubSub\Message;
use Marko\PubSub\Redis\Driver\RedisSubscription;
use Marko\PubSub\SubscriberInterface;
use Marko\PubSub\Subscription;
use Marko\Testing\Fake\FakeConfigRepository;
use Revolt\EventLoop;
use Revolt\EventLoop\UncaughtThrowable;
use Time\Duration;

// Test stubs
class FakeSubscriber implements SubscriberInterface
{
    /** @var array<int, string[]> */
    public array $subscribedChannels = [];

    private ?Subscription $nextSubscription = null;

    public function setNextSubscription(
        Subscription $subscription,
    ): void {
        $this->nextSubscription = $subscription;
    }

    public function subscribe(
        string ...$channels,
    ): Subscription {
        $this->subscribedChannels[] = $channels;

        return $this->nextSubscription ?? new FakeSubscription([]);
    }

    public function psubscribe(
        string ...$patterns,
    ): Subscription {
        return new FakeSubscription([]);
    }
}

class FakeSubscription implements Subscription
{
    public bool $cancelled = false;

    /**
     * @param array<int, Message> $messages
     */
    public function __construct(
        private array $messages,
    ) {}

    public function getIterator(
        ?Duration $idleAfter = null,
    ): Generator {
        foreach ($this->messages as $message) {
            yield $message;
        }
    }

    public function cancel(): void
    {
        $this->cancelled = true;
    }
}

class FakeMessageHandler implements MessageHandlerInterface
{
    /** @var array<int, Message> */
    public array $handled = [];

    public function handle(
        Message $message,
    ): void {
        $this->handled[] = $message;
    }
}

class TestEventLoopRunner extends EventLoopRunner
{
    /** @var array<int, callable> */
    public array $queued = [];

    /** @var array<int, array{signal: int, handler: callable}> */
    public array $signals = [];

    public function queue(
        callable $callback,
    ): void {
        $this->queued[] = $callback;
    }

    public function onSignal(
        int $signal,
        callable $handler,
    ): void {
        $this->signals[] = ['signal' => $signal, 'handler' => $handler];
    }

    protected function doRun(): void
    {
        foreach ($this->queued as $callback) {
            $callback();
        }
    }
}

function makeRunner(): TestEventLoopRunner
{
    return new TestEventLoopRunner();
}

function makeOutput(): array
{
    $stream = fopen('php://memory', 'r+');

    return ['stream' => $stream, 'output' => new Output($stream)];
}

function makeInput(): Input
{
    return new Input(['marko', 'pubsub:listen']);
}

it('has Command attribute with name pubsub:listen and description', function (): void {
    $reflection = new ReflectionClass(PubSubListenCommand::class);
    $attributes = $reflection->getAttributes(Command::class);

    expect($attributes)->toHaveCount(1)
        ->and($attributes[0]->newInstance()->name)->toBe('pubsub:listen')
        ->and($attributes[0]->newInstance()->description)->not->toBeEmpty();
});

it('implements CommandInterface', function (): void {
    $reflection = new ReflectionClass(PubSubListenCommand::class);

    expect($reflection->implementsInterface(CommandInterface::class))->toBeTrue();
});

it('starts the event loop via EventLoopRunner when executed', function (): void {
    $runCalled = false;

    $runner = new class ($runCalled) extends EventLoopRunner
    {
        public function __construct(
            /** @noinspection PhpPropertyOnlyWrittenInspection - Reference property modifies external variable */
            private bool &$runCalled,
        ) {}

        protected function doRun(): void
        {
            $this->runCalled = true;
        }
    };

    ['output' => $output] = makeOutput();
    $input = makeInput();

    $config = new FakeConfigRepository([
        'amphp.shutdown_timeout' => 30,
        'amphp.channels' => ['test-channel'],
    ]);
    $amphpConfig = new AmphpConfig($config);
    $subscriber = new FakeSubscriber();
    $handler = new FakeMessageHandler();

    $command = new PubSubListenCommand($runner, $amphpConfig, $subscriber, $handler);
    $command->execute($input, $output);

    expect($runCalled)->toBeTrue();
});

it('outputs startup message to Output', function (): void {
    $runner = new class () extends EventLoopRunner
    {
        protected function doRun(): void {}
    };

    ['stream' => $stream, 'output' => $output] = makeOutput();
    $input = makeInput();

    $config = new FakeConfigRepository([
        'amphp.shutdown_timeout' => 30,
        'amphp.channels' => ['test-channel'],
    ]);
    $amphpConfig = new AmphpConfig($config);
    $subscriber = new FakeSubscriber();
    $handler = new FakeMessageHandler();

    $command = new PubSubListenCommand($runner, $amphpConfig, $subscriber, $handler);
    $command->execute($input, $output);

    rewind($stream);
    $result = stream_get_contents($stream);

    expect($result)->toContain('Starting pub/sub listener...');
});

it('returns 0 on successful completion', function (): void {
    $runner = new class () extends EventLoopRunner
    {
        protected function doRun(): void {}
    };

    ['output' => $output] = makeOutput();
    $input = makeInput();

    $config = new FakeConfigRepository([
        'amphp.shutdown_timeout' => 30,
        'amphp.channels' => ['test-channel'],
    ]);
    $amphpConfig = new AmphpConfig($config);
    $subscriber = new FakeSubscriber();
    $handler = new FakeMessageHandler();

    $command = new PubSubListenCommand($runner, $amphpConfig, $subscriber, $handler);
    $exitCode = $command->execute($input, $output);

    expect($exitCode)->toBe(0);
});

it('subscribes to the configured pub/sub channels', function (): void {
    $runner = makeRunner();
    $config = new FakeConfigRepository([
        'amphp.shutdown_timeout' => 30,
        'amphp.channels' => ['orders', 'notifications'],
    ]);
    $amphpConfig = new AmphpConfig($config);
    $subscriber = new FakeSubscriber();
    $handler = new FakeMessageHandler();

    ['output' => $output] = makeOutput();
    $input = makeInput();

    $command = new PubSubListenCommand($runner, $amphpConfig, $subscriber, $handler);
    $command->execute($input, $output);

    expect($subscriber->subscribedChannels)->toHaveCount(1)
        ->and($subscriber->subscribedChannels[0])->toBe(['orders', 'notifications']);
});

it('dispatches a received message to the configured handler', function (): void {
    $runner = makeRunner();
    $config = new FakeConfigRepository([
        'amphp.shutdown_timeout' => 30,
        'amphp.channels' => ['orders'],
    ]);
    $amphpConfig = new AmphpConfig($config);
    $subscriber = new FakeSubscriber();
    $handler = new FakeMessageHandler();

    $message = new Message('orders', '{"id":1}');
    $subscription = new FakeSubscription([$message]);
    $subscriber->setNextSubscription($subscription);

    ['output' => $output] = makeOutput();
    $input = makeInput();

    $command = new PubSubListenCommand($runner, $amphpConfig, $subscriber, $handler);
    $command->execute($input, $output);

    expect($handler->handled)->toHaveCount(1)
        ->and($handler->handled[0])->toBe($message);
});

it('throws AmphpException when no channels are configured', function (): void {
    $runner = makeRunner();
    $config = new FakeConfigRepository([
        'amphp.shutdown_timeout' => 30,
        'amphp.channels' => [],
    ]);
    $amphpConfig = new AmphpConfig($config);
    $subscriber = new FakeSubscriber();
    $handler = new FakeMessageHandler();

    ['output' => $output] = makeOutput();
    $input = makeInput();

    $command = new PubSubListenCommand($runner, $amphpConfig, $subscriber, $handler);

    expect(fn () => $command->execute($input, $output))
        ->toThrow(AmphpException::class);
});

it('stops the listener on shutdown signal', function (): void {
    $runner = new class () extends TestEventLoopRunner
    {
        protected function doRun(): void
        {
            // Simulate signal firing: fire the SIGINT handler
            foreach ($this->signals as $registeredSignal) {
                if ($registeredSignal['signal'] === SIGINT) {
                    ($registeredSignal['handler'])();
                    break;
                }
            }
        }
    };

    $config = new FakeConfigRepository([
        'amphp.shutdown_timeout' => 30,
        'amphp.channels' => ['orders'],
    ]);
    $amphpConfig = new AmphpConfig($config);
    $subscriber = new FakeSubscriber();
    $subscription = new FakeSubscription([]);
    $subscriber->setNextSubscription($subscription);
    $handler = new FakeMessageHandler();

    ['output' => $output] = makeOutput();
    $input = makeInput();

    $command = new PubSubListenCommand($runner, $amphpConfig, $subscriber, $handler);
    $command->execute($input, $output);

    expect($subscription->cancelled)->toBeTrue();
});

it('bounds graceful shutdown by the configured shutdown_timeout', function (): void {
    $shutdownTimeout = 5;

    $timeoutUsed = null;

    $runner = new class ($timeoutUsed) extends TestEventLoopRunner
    {
        public function __construct(
            /** @noinspection PhpPropertyOnlyWrittenInspection - Reference property modifies external variable */
            private mixed &$timeoutUsed,
        ) {}

        public function delay(
            float $seconds,
            callable $callback,
        ): void {
            $this->timeoutUsed = $seconds;
            $callback();
        }

        protected function doRun(): void
        {
            // Simulate signal: fire SIGINT handler
            foreach ($this->signals as $registeredSignal) {
                if ($registeredSignal['signal'] === SIGINT) {
                    ($registeredSignal['handler'])();
                    break;
                }
            }
        }
    };

    $config = new FakeConfigRepository([
        'amphp.shutdown_timeout' => $shutdownTimeout,
        'amphp.channels' => ['orders'],
    ]);
    $amphpConfig = new AmphpConfig($config);
    $subscriber = new FakeSubscriber();
    $subscription = new FakeSubscription([]);
    $subscriber->setNextSubscription($subscription);
    $handler = new FakeMessageHandler();

    ['output' => $output] = makeOutput();
    $input = makeInput();

    $command = new PubSubListenCommand($runner, $amphpConfig, $subscriber, $handler);
    $command->execute($input, $output);

    expect($timeoutUsed)->toBe((float) $shutdownTimeout);
});

// Tests on the real event loop

class PubSubListenLoopHandler implements MessageHandlerInterface
{
    /** @var list<string> */
    public array $log = [];

    public function __construct(
        private readonly float $workSeconds,
        private readonly ?Throwable $failure = null,
    ) {}

    public function handle(
        Message $message,
    ): void {
        $this->log[] = 'started:' . $message->payload;
        delay($this->workSeconds);

        if ($this->failure !== null) {
            throw $this->failure;
        }

        $this->log[] = 'finished:' . $message->payload;
    }
}

class PubSubListenQueueSubscription implements Subscription
{
    public int $cancelCalls = 0;

    public function __construct(
        private readonly Queue $queue,
        private readonly ?string $pushOnCancel = null,
        private readonly bool $completeOnCancel = true,
        private readonly float $cancelSeconds = 0.0,
    ) {}

    public function getIterator(
        ?Duration $idleAfter = null,
    ): Generator {
        foreach ($this->queue->iterate() as $payload) {
            yield new Message('orders', $payload);
        }
    }

    public function cancel(): void
    {
        $this->cancelCalls++;

        if ($this->cancelSeconds > 0.0) {
            delay($this->cancelSeconds);
        }

        if ($this->pushOnCancel !== null) {
            $this->queue->pushAsync($this->pushOnCancel)->ignore();
        }

        if ($this->completeOnCancel) {
            $this->queue->complete();
        }
    }
}

function makePubSubListenQueue(
    string ...$payloads,
): Queue {
    $queue = new Queue(10);

    foreach ($payloads as $payload) {
        $queue->pushAsync($payload)->ignore();
    }

    return $queue;
}

function resetPubSubListenLoop(): void
{
    foreach (EventLoop::getIdentifiers() as $identifier) {
        EventLoop::cancel($identifier);
    }

    // Older tests stop the real driver outside a run, which makes the next run return at once
    EventLoop::run();
}

function makePubSubListenRedisSubscription(
    Queue $queue,
): RedisSubscription {
    $amphpSubscription = new AmphpRedisSubscription($queue->iterate(), static function () use ($queue): void {
        if (!$queue->isComplete()) {
            $queue->complete();
        }
    });

    return new RedisSubscription([$amphpSubscription], 'marko:', ['orders']);
}

/**
 * @param array<int, array{0: float, 1: int}> $signals Seconds after the start and the signal to send
 * @return array{exitCode: ?int, output: string, elapsed: float, guardFired: bool, exception: ?Throwable}
 */
function runPubSubListenOnRealLoop(
    Subscription $subscription,
    MessageHandlerInterface $handler,
    int $shutdownTimeout,
    array $signals = [],
): array {
    resetPubSubListenLoop();

    $guardFired = false;
    $exitCode = null;
    $exception = null;

    foreach ([SIGINT, SIGTERM] as $signal) {
        EventLoop::onSignal($signal, static function (): void {});
    }

    EventLoop::delay(20, static function () use (&$guardFired): void {
        $guardFired = true;
        EventLoop::getDriver()->stop();
    });

    foreach ($signals as [$seconds, $signal]) {
        EventLoop::delay($seconds, static function () use ($signal): void {
            posix_kill(getmypid(), $signal);
        });
    }

    $subscriber = new FakeSubscriber();
    $subscriber->setNextSubscription($subscription);
    ['stream' => $stream, 'output' => $output] = makeOutput();
    $command = new PubSubListenCommand(
        new EventLoopRunner(),
        new AmphpConfig(new FakeConfigRepository([
            'amphp.shutdown_timeout' => $shutdownTimeout,
            'amphp.channels' => ['orders'],
        ])),
        $subscriber,
        $handler,
    );

    $start = hrtime(true);

    try {
        $exitCode = $command->execute(makeInput(), $output);
    } catch (Throwable $caught) {
        $exception = $caught;
    } finally {
        $elapsed = (hrtime(true) - $start) / 1e9;
        resetPubSubListenLoop();
    }

    rewind($stream);

    return [
        'exitCode' => $exitCode,
        'output' => (string) stream_get_contents($stream),
        'elapsed' => $elapsed,
        'guardFired' => $guardFired,
        'exception' => $exception,
    ];
}

it('finishes the message being handled before it stops on SIGINT', function (): void {
    $queue = makePubSubListenQueue('a');
    $handler = new PubSubListenLoopHandler(0.6);

    $result = runPubSubListenOnRealLoop(
        makePubSubListenRedisSubscription($queue),
        $handler,
        30,
        [[0.2, SIGINT]],
    );

    expect($result['guardFired'])->toBeFalse()
        ->and($handler->log)->toBe(['started:a', 'finished:a'])
        ->and($result['exitCode'])->toBe(0)
        ->and($result['elapsed'])->toBeLessThan(10.0);
});

it('finishes the message being handled before it stops on SIGTERM', function (): void {
    $queue = makePubSubListenQueue('a');
    $handler = new PubSubListenLoopHandler(0.6);

    $result = runPubSubListenOnRealLoop(
        makePubSubListenRedisSubscription($queue),
        $handler,
        30,
        [[0.2, SIGTERM]],
    );

    expect($result['guardFired'])->toBeFalse()
        ->and($handler->log)->toBe(['started:a', 'finished:a'])
        ->and($result['exitCode'])->toBe(0)
        ->and($result['elapsed'])->toBeLessThan(10.0);
});

it('stops after shutdown_timeout when a handler does not finish', function (): void {
    $queue = makePubSubListenQueue('a');
    $handler = new PubSubListenLoopHandler(30);

    $result = runPubSubListenOnRealLoop(
        makePubSubListenRedisSubscription($queue),
        $handler,
        1,
        [[0.2, SIGINT]],
    );

    expect($result['guardFired'])->toBeFalse()
        ->and($handler->log)->toBe(['started:a'])
        ->and($result['exitCode'])->toBe(0)
        ->and($result['elapsed'])->toBeGreaterThan(1.0)
        ->toBeLessThan(10.0);
});

it('stops at once when shutdown_timeout is 0', function (): void {
    $queue = makePubSubListenQueue('a');
    $handler = new PubSubListenLoopHandler(30);

    $result = runPubSubListenOnRealLoop(
        makePubSubListenRedisSubscription($queue),
        $handler,
        0,
        [[0.2, SIGINT]],
    );

    expect($result['guardFired'])->toBeFalse()
        ->and($handler->log)->toBe(['started:a'])
        ->and($result['exitCode'])->toBe(0)
        ->and($result['elapsed'])->toBeLessThan(10.0);
});

it('does not handle another message after the signal', function (): void {
    $queue = makePubSubListenQueue('a', 'b');
    $handler = new PubSubListenLoopHandler(0.6);

    $buffered = runPubSubListenOnRealLoop(
        new PubSubListenQueueSubscription($queue),
        $handler,
        30,
        [[0.2, SIGINT]],
    );

    $emptyQueue = new Queue(10);
    $lateHandler = new PubSubListenLoopHandler(0.6);

    $late = runPubSubListenOnRealLoop(
        new PubSubListenQueueSubscription($emptyQueue, pushOnCancel: 'late'),
        $lateHandler,
        30,
        [[0.2, SIGINT]],
    );

    expect($buffered['guardFired'])->toBeFalse()
        ->and($handler->log)->toBe(['started:a', 'finished:a'])
        ->and($late['guardFired'])->toBeFalse()
        ->and($lateHandler->log)->toBeEmpty();
});

it('returns 1 when the subscription ends without a signal', function (): void {
    $queue = makePubSubListenQueue('a');
    $queue->complete();
    $handler = new PubSubListenLoopHandler(0.1);

    $result = runPubSubListenOnRealLoop(
        makePubSubListenRedisSubscription($queue),
        $handler,
        30,
    );

    expect($result['guardFired'])->toBeFalse()
        ->and($handler->log)->toBe(['started:a', 'finished:a'])
        ->and($result['exitCode'])->toBe(1)
        ->and($result['output'])->toContain('Subscription ended without a stop signal. Listener stopped.');
});

it('stops within shutdown_timeout when cancelling the subscription hangs', function (): void {
    $subscription = new PubSubListenQueueSubscription(
        new Queue(10),
        completeOnCancel: false,
        cancelSeconds: 30,
    );

    $result = runPubSubListenOnRealLoop(
        $subscription,
        new PubSubListenLoopHandler(0.1),
        1,
        [[0.2, SIGINT]],
    );

    expect($result['guardFired'])->toBeFalse()
        ->and($result['exitCode'])->toBe(0)
        ->and($result['elapsed'])->toBeLessThan(10.0);
});

it('ignores a second signal while stopping', function (): void {
    $queue = makePubSubListenQueue('a');
    $subscription = new PubSubListenQueueSubscription($queue, completeOnCancel: false);
    $handler = new PubSubListenLoopHandler(0.6);

    $result = runPubSubListenOnRealLoop(
        $subscription,
        $handler,
        30,
        [[0.2, SIGINT], [0.3, SIGTERM]],
    );

    expect($result['guardFired'])->toBeFalse()
        ->and($handler->log)->toBe(['started:a', 'finished:a'])
        ->and($result['exitCode'])->toBe(0)
        ->and($subscription->cancelCalls)->toBe(1)
        ->and($result['elapsed'])->toBeLessThan(10.0);
});

it('surfaces a handler exception thrown while stopping', function (): void {
    $queue = makePubSubListenQueue('a');
    $failure = new RuntimeException('handler failed');
    $handler = new PubSubListenLoopHandler(0.6, $failure);

    $result = runPubSubListenOnRealLoop(
        makePubSubListenRedisSubscription($queue),
        $handler,
        30,
        [[0.2, SIGINT]],
    );

    expect($result['guardFired'])->toBeFalse()
        ->and($result['exception'])->toBeInstanceOf(UncaughtThrowable::class)
        ->and($result['exception']->getPrevious())->toBe($failure);
});
