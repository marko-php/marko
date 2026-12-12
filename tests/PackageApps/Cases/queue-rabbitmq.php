<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Queue\QueueInterface;
use Marko\Queue\Rabbitmq\Exceptions\RabbitmqException;
use Marko\Tests\PackageApps\PackageCase;
use PackageApps\QueueRabbitmq\RecordingJob;

/*
 * A server driver: the case needs no RabbitMQ and proves the wiring up to the connection. The live tests of
 * the package (packages/queue-rabbitmq/tests/Integration) run against a real broker in the integration-services
 * group.
 */
return new PackageCase(
    with: ['log-file', 'encryption-openssl'],
    env: [
        'ENCRYPTION_KEY' => base64_encode(str_repeat('k', 32)),
        'RABBITMQ_HOST' => '127.0.0.1',
        'RABBITMQ_PORT' => '1',
    ],
    files: [
        ...packageAppModule('PackageApps\\QueueRabbitmq\\'),
        'app/package-app/src/RecordingJob.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\QueueRabbitmq;

            use Marko\Queue\Job;

            class RecordingJob extends Job
            {
                public function handle(): void {}
            }
            PHP,
    ],
    use: function (Application $app): void {
        $queue = $app->container->get(QueueInterface::class);

        // Nothing listens on port 1, so the first call that needs the broker fails
        $size = null;
        $pushed = null;

        try {
            $queue->size();
        } catch (RabbitmqException $e) {
            $size = $e;
        }

        try {
            $queue->push(new RecordingJob());
        } catch (RabbitmqException $e) {
            $pushed = $e;
        }

        // The interface resolves to an interceptor, so the driver shows in what it does
        expect($size)->toBeInstanceOf(RabbitmqException::class)
            ->and($size->getMessage())->toContain('Could not connect to RabbitMQ at 127.0.0.1:1')
            ->and($pushed)->toBeInstanceOf(RabbitmqException::class)
            ->and($pushed->getMessage())->toContain('Could not connect to RabbitMQ at 127.0.0.1:1');
    },
);
