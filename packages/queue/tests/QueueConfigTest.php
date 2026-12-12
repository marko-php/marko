<?php

declare(strict_types=1);

use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Queue\Exceptions\QueueException;
use Marko\Queue\QueueConfig;
use Marko\Testing\Fake\FakeConfigRepository;
use Time\Duration;

describe('QueueConfig', function (): void {
    it('loads driver setting', function (): void {
        $config = new FakeConfigRepository([
            'queue.driver' => 'database',
        ]);

        $queueConfig = new QueueConfig($config);

        expect($queueConfig->driver())->toBe('database');
    });

    it('loads connection setting', function (): void {
        $config = new FakeConfigRepository([
            'queue.connection' => 'redis',
        ]);

        $queueConfig = new QueueConfig($config);

        expect($queueConfig->connection())->toBe('redis');
    });

    it('loads queue name setting', function (): void {
        $config = new FakeConfigRepository([
            'queue.queue' => 'high-priority',
        ]);

        $queueConfig = new QueueConfig($config);

        expect($queueConfig->queue())->toBe('high-priority');
    });

    it('loads retry_after setting', function (): void {
        $config = new FakeConfigRepository([
            'queue.retry_after' => 120,
        ]);

        $queueConfig = new QueueConfig($config);

        expect($queueConfig->retryAfter())->toEqual(Duration::fromSeconds(120));
    });

    it('returns queue.retry_after seconds as a Duration', function (): void {
        $queueConfig = new QueueConfig(new FakeConfigRepository(['queue.retry_after' => 120]));

        expect($queueConfig->retryAfter())->toEqual(Duration::fromSeconds(120));
    });

    it('returns a queue\'s own retry_after as a Duration', function (): void {
        $queueConfig = new QueueConfig(new FakeConfigRepository([
            'queue.retry_after' => 300,
            'queue.queues' => ['engine' => ['retry_after' => 3900]],
        ]));

        expect($queueConfig->retryAfter('engine'))->toEqual(Duration::fromSeconds(3900));
    });

    it('returns every per-queue retry_after as a Duration keyed by queue name', function (): void {
        $queueConfig = new QueueConfig(new FakeConfigRepository([
            'queue.retry_after' => 300,
            'queue.queues' => ['engine' => ['retry_after' => 3900], 'mail' => [], 'reports' => ['retry_after' => 600]],
        ]));

        expect($queueConfig->queueRetryAfters())->toEqual([
            'engine' => Duration::fromSeconds(3900),
            'reports' => Duration::fromSeconds(600),
        ]);
    });

    it('returns queue.timeout seconds as a Duration', function (): void {
        $queueConfig = new QueueConfig(new FakeConfigRepository(['queue.timeout' => 45]));

        expect($queueConfig->timeout())->toEqual(Duration::fromSeconds(45));
    });

    it('returns a zero Duration when queue.timeout is 0', function (): void {
        $queueConfig = new QueueConfig(new FakeConfigRepository(['queue.timeout' => 0]));

        expect($queueConfig->timeout())->toEqual(Duration::fromSeconds(0));
    });

    it('loads the timeout setting', function (): void {
        $queueConfig = new QueueConfig(new FakeConfigRepository(['queue.timeout' => 45]));

        expect($queueConfig->timeout())->toEqual(Duration::fromSeconds(45));
    });

    it('ships a default timeout below the default retry_after', function (): void {
        $defaults = require dirname(__DIR__) . '/config/queue.php';

        expect($defaults['timeout'])->toBe(60)
            ->and($defaults['timeout'])->toBeLessThan($defaults['retry_after']);
    });

    it('loads the restart_signal setting', function (): void {
        $queueConfig = new QueueConfig(new FakeConfigRepository(['queue.restart_signal' => 'var/queue/restart']));

        expect($queueConfig->restartSignal())->toBe('var/queue/restart');
    });

    it('ships a restart_signal path relative to the project root', function (): void {
        $defaults = require dirname(__DIR__) . '/config/queue.php';

        expect($defaults['restart_signal'])->toBe('storage/queue/restart');
    });

    it('loads the restart_signal_driver setting', function (): void {
        $queueConfig = new QueueConfig(new FakeConfigRepository(['queue.restart_signal_driver' => 'cache']));

        expect($queueConfig->restartSignalDriver())->toBe('cache');
    });

    it('ships the file restart signal driver as the default', function (): void {
        $defaults = require dirname(__DIR__) . '/config/queue.php';

        expect($defaults['restart_signal_driver'])->toBe('file');
    });

    it('loads max_attempts setting', function (): void {
        $config = new FakeConfigRepository([
            'queue.max_attempts' => 5,
        ]);

        $queueConfig = new QueueConfig($config);

        expect($queueConfig->maxAttempts())->toBe(5);
    });

    it('uses default config values from config file', function (): void {
        // Defaults are now provided by config/queue.php, not fallback parameters
        // This test verifies the expected default values match config file
        $config = new FakeConfigRepository([
            'queue.driver' => 'sync',
            'queue.connection' => 'default',
            'queue.queue' => 'default',
            'queue.retry_after' => 90,
            'queue.max_attempts' => 3,
        ]);

        $queueConfig = new QueueConfig($config);

        expect($queueConfig->driver())->toBe('sync')
            ->and($queueConfig->connection())->toBe('default')
            ->and($queueConfig->queue())->toBe('default')
            ->and($queueConfig->retryAfter())->toEqual(Duration::fromSeconds(90))
            ->and($queueConfig->maxAttempts())->toBe(3);
    });

    it('throws ConfigNotFoundException when required config is missing', function (): void {
        $emptyConfig = new FakeConfigRepository();
        $queueConfig = new QueueConfig($emptyConfig);

        expect(fn () => $queueConfig->driver())->toThrow(ConfigNotFoundException::class);
    });

    it('allows custom config values to override defaults', function (): void {
        $customConfig = new FakeConfigRepository([
            'queue.driver' => 'database',
            'queue.connection' => 'mysql',
            'queue.queue' => 'high-priority',
            'queue.retry_after' => 300,
            'queue.max_attempts' => 5,
        ]);
        $customQueueConfig = new QueueConfig($customConfig);

        expect($customQueueConfig->driver())->toBe('database')
            ->and($customQueueConfig->connection())->toBe('mysql')
            ->and($customQueueConfig->queue())->toBe('high-priority')
            ->and($customQueueConfig->retryAfter())->toEqual(Duration::fromSeconds(300))
            ->and($customQueueConfig->maxAttempts())->toBe(5);
    });

    it('returns the configured int or list backoff', function (): void {
        $intConfig = new QueueConfig(new FakeConfigRepository(['queue.backoff' => 15]));
        $listConfig = new QueueConfig(new FakeConfigRepository(['queue.backoff' => [10, 60, 300]]));

        expect($intConfig->backoff())->toBe(15)
            ->and($listConfig->backoff())->toBe([10, 60, 300]);
    });

    it('returns null for backoff when the key is null or absent', function (): void {
        $nullConfig = new QueueConfig(new FakeConfigRepository(['queue.backoff' => null]));
        $absentConfig = new QueueConfig(new FakeConfigRepository());

        expect($nullConfig->backoff())->toBeNull()
            ->and($absentConfig->backoff())->toBeNull();
    });

    it('throws QueueException when queue.backoff is not an int, list or null', function (): void {
        $config = new QueueConfig(new FakeConfigRepository(['queue.backoff' => '30']));

        expect(fn () => $config->backoff())->toThrow(QueueException::class, 'Invalid queue backoff');
    });

    it('throws QueueException for a queue.backoff list with a non-int entry', function (): void {
        $config = new QueueConfig(new FakeConfigRepository(['queue.backoff' => [10, 'soon']]));

        expect(fn () => $config->backoff())
            ->toThrow(QueueException::class, 'Invalid queue backoff in config queue.backoff');
    });

    it('throws QueueException for a negative queue.backoff', function (): void {
        $config = new QueueConfig(new FakeConfigRepository(['queue.backoff' => -10]));

        expect(fn () => $config->backoff())
            ->toThrow(QueueException::class, 'Invalid queue backoff in config queue.backoff');
    });

    it('returns a queue\'s own retry_after from queue.queues', function (): void {
        $config = new QueueConfig(new FakeConfigRepository([
            'queue.retry_after' => 300,
            'queue.queues' => ['engine' => ['retry_after' => 3900]],
        ]));

        expect($config->retryAfter('engine'))->toEqual(Duration::fromSeconds(3900))
            ->and($config->retryAfterKey('engine'))->toBe('queue.queues.engine.retry_after');
    });

    it('falls back to the global retry_after for a queue without its own', function (): void {
        $config = new QueueConfig(new FakeConfigRepository([
            'queue.retry_after' => 300,
            'queue.queues' => ['engine' => ['retry_after' => 3900], 'mail' => []],
        ]));

        expect($config->retryAfter())->toEqual(Duration::fromSeconds(300))
            ->and($config->retryAfter('default'))->toEqual(Duration::fromSeconds(300))
            ->and($config->retryAfter('mail'))->toEqual(Duration::fromSeconds(300))
            ->and($config->retryAfterKey('default'))->toBe('queue.retry_after')
            ->and($config->retryAfterKey())->toBe('queue.retry_after');
    });

    it('falls back to the global retry_after when queue.queues is absent', function (): void {
        $config = new QueueConfig(new FakeConfigRepository(['queue.retry_after' => 120]));

        expect($config->retryAfter('engine'))->toEqual(Duration::fromSeconds(120))
            ->and($config->queueRetryAfters())->toBe([]);
    });

    it('lists every queue that sets its own retry_after', function (): void {
        $config = new QueueConfig(new FakeConfigRepository([
            'queue.retry_after' => 300,
            'queue.queues' => ['engine' => ['retry_after' => 3900], 'mail' => [], 'reports' => ['retry_after' => 600]],
        ]));

        expect($config->queueRetryAfters())->toEqual([
            'engine' => Duration::fromSeconds(3900),
            'reports' => Duration::fromSeconds(600),
        ]);
    });

    it('reads a queue name that contains a dot as one queue', function (): void {
        $config = new QueueConfig(new FakeConfigRepository([
            'queue.retry_after' => 300,
            'queue.queues' => ['video.render' => ['retry_after' => 3900]],
        ]));

        expect($config->retryAfter('video.render'))->toEqual(Duration::fromSeconds(3900));
    });

    it('throws QueueException for a per-queue retry_after that is not a positive int', function (mixed $value): void {
        $config = new QueueConfig(new FakeConfigRepository([
            'queue.retry_after' => 300,
            'queue.queues' => ['engine' => ['retry_after' => $value]],
        ]));

        expect(fn () => $config->retryAfter('engine'))
            ->toThrow(QueueException::class, 'Invalid queue.queues.engine.retry_after');
    })->with([
        'zero' => [0],
        'negative' => [-5],
        'string' => ['3900'],
        'null' => [null],
    ]);

    it('throws QueueException when queue.queues or a queue entry is not an array', function (mixed $queues): void {
        $config = new QueueConfig(new FakeConfigRepository([
            'queue.retry_after' => 300,
            'queue.queues' => $queues,
        ]));

        expect(fn () => $config->retryAfter('engine'))->toThrow(QueueException::class, 'Invalid queue.queues');
    })->with([
        'queues not an array' => ['engine'],
        'entry not an array' => [['engine' => 3900]],
    ]);

    it('ships an empty queues map in config/queue.php', function (): void {
        $config = require dirname(__DIR__) . '/config/queue.php';

        expect($config)->toHaveKey('queues')
            ->and($config['queues'])->toBe([]);
    });

    it('ships a null backoff in config/queue.php', function (): void {
        $config = require dirname(__DIR__) . '/config/queue.php';

        expect($config)->toHaveKey('backoff')
            ->and($config['backoff'])->toBeNull();
    });
});
