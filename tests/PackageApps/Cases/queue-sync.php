<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Queue\Exceptions\JobFailedException;
use Marko\Queue\QueueInterface;
use Marko\Tests\PackageApps\PackageCase;
use PackageApps\QueueSync\FailingJob;
use PackageApps\QueueSync\RecordingJob;

return new PackageCase(
    with: ['log-file', 'encryption-openssl'],
    env: ['ENCRYPTION_KEY' => base64_encode(str_repeat('k', 32))],
    files: [
        ...packageAppModule('PackageApps\\QueueSync\\'),
        'app/package-app/src/RecordingJob.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\QueueSync;

            use Marko\Queue\Job;

            class RecordingJob extends Job
            {
                public function __construct(
                    public readonly string $markerPath,
                    public readonly string $message,
                ) {}

                public function handle(): void
                {
                    file_put_contents($this->markerPath, $this->message);
                }
            }
            PHP,
        'app/package-app/src/FailingJob.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\QueueSync;

            use Marko\Queue\Job;
            use RuntimeException;

            class FailingJob extends Job
            {
                public function handle(): void
                {
                    throw new RuntimeException('The payment gateway is down');
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $queue = $app->container->get(QueueInterface::class);
        $marker = getcwd() . '/storage/recorded.txt';

        $result = $queue->push(new RecordingJob($marker, 'ran while pushing'));

        // No worker has run: the job was done by the push itself
        expect($result->pushed)->toBeTrue()
            ->and(file_get_contents($marker))->toBe('ran while pushing')
            ->and($queue->size())->toBe(0)
            ->and($queue->pop())->toBeNull()
            ->and(fn () => $queue->push(new FailingJob()))
            ->toThrow(JobFailedException::class, 'The payment gateway is down');
    },
);
