<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Core\Support\ErrorCapture;
use Marko\Queue\FailedJobRepositoryInterface;
use Marko\Queue\PushResult;
use Marko\Queue\QueueInterface;
use Marko\Redis\Exceptions\RedisConnectionException;
use Marko\Tests\PackageApps\PackageCase;
use PackageApps\QueueRedis\RecordingJob;

/*
 * A server driver: the case needs no Redis server and proves the wiring up to the connection. Nothing listens on
 * port 1, so the first call that needs the server fails with the documented exception.
 */
return new PackageCase(
    with: ['log-file', 'encryption-openssl'],
    env: [
        'ENCRYPTION_KEY' => base64_encode(str_repeat('k', 32)),
        'REDIS_HOST' => '127.0.0.1',
        'REDIS_PORT' => '1',
        'REDIS_SCHEME' => 'tcp',
    ],
    files: [
        ...packageAppModule('PackageApps\\QueueRedis\\'),
        'app/package-app/src/RecordingJob.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\QueueRedis;

            use Marko\Queue\Job;

            class RecordingJob extends Job
            {
                public function handle(): void {}
            }
            PHP,
    ],
    use: function (Application $app): void {
        $queue = $app->container->get(QueueInterface::class);
        $failedJobs = $app->container->get(FailedJobRepositoryInterface::class);

        $size = null;
        $pushed = null;
        $failed = null;

        try {
            ErrorCapture::run($warning, fn (): int => $queue->size());
        } catch (RedisConnectionException $e) {
            $size = $e;
        }

        try {
            ErrorCapture::run($warning, fn (): PushResult => $queue->push(new RecordingJob()));
        } catch (RedisConnectionException $e) {
            $pushed = $e;
        }

        try {
            ErrorCapture::run($warning, fn (): array => $failedJobs->all());
        } catch (RedisConnectionException $e) {
            $failed = $e;
        }

        // The queue interface resolves to an interceptor, so the driver shows in what it does
        expect($size)->toBeInstanceOf(RedisConnectionException::class)
            ->and($size->getMessage())->toContain('Could not connect to Redis at 127.0.0.1:1')
            ->and($pushed)->toBeInstanceOf(RedisConnectionException::class)
            ->and($pushed->getMessage())->toContain('Could not connect to Redis at 127.0.0.1:1')
            ->and($failed)->toBeInstanceOf(RedisConnectionException::class)
            ->and($failed->getMessage())->toContain('Could not connect to Redis at 127.0.0.1:1');
    },
);
