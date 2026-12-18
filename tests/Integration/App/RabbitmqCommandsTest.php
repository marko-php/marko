<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Queue\Rabbitmq\Tests\Fixtures\IntegrationRabbitmq;
use Marko\Tests\PackageApps\PackageApp;
use Marko\Tests\PackageApps\PackageCase;

require_once dirname(__DIR__, 2) . '/PackageApps/support.php';

/*
 * The queue commands of marko/queue on a real RabbitMQ broker where no job has failed, booted through
 * Application::boot() with the real module.php files. The broker comes from IntegrationRabbitmq (the
 * MARKO_TEST_RABBITMQ_* variables). Unlike the other files of this folder it needs no Postgres or Redis,
 * so it does not call setUpIntegrationTest().
 *
 * A fresh broker means the default queue and failed_jobs do not exist: both are deleted before and after
 * every test, with the exchange of the test.
 */

pest()->group('integration-services');

beforeEach(function (): void {
    if (IntegrationRabbitmq::unavailable()) {
        $this->markTestSkipped(IntegrationRabbitmq::skipReason());
    }

    $this->exchange = IntegrationRabbitmq::uniqueName('live-exchange');
    // Set only once a broker is there: afterEach also runs after a skip and must then do nothing
    $this->cleanUp = fn () => IntegrationRabbitmq::cleanUp(['default', 'failed_jobs'], [$this->exchange]);
    ($this->cleanUp)();
});

afterEach(function (): void {
    if (isset($this->cleanUp)) {
        ($this->cleanUp)();
    }
});

it('runs every queue command on a fresh broker', function (
    string $command,
    array $arguments,
    int $exitCode,
    array $expectedOutput,
): void {
    $result = null;

    // A new app for every command: the first failing command closes the channel of the next one
    PackageApp::uses('queue-rabbitmq', new PackageCase(
        with: ['log-file', 'encryption-openssl'],
        env: [
            'ENCRYPTION_KEY' => base64_encode(str_repeat('k', 32)),
            'RABBITMQ_HOST' => (string) IntegrationRabbitmq::host(),
            'RABBITMQ_PORT' => (string) IntegrationRabbitmq::port(),
            'RABBITMQ_USER' => 'guest',
            'RABBITMQ_PASSWORD' => 'guest',
            'RABBITMQ_VHOST' => '/',
            'RABBITMQ_EXCHANGE' => $this->exchange,
        ],
        use: function (Application $app) use ($command, $arguments, &$result): void {
            $result = runIntegrationCommand($app, $command, $arguments);
        },
    ));

    expect($result['exitCode'])->toBe($exitCode, $result['output'])
        ->and($result['output'])->toContain(...$expectedOutput);
})->with([
    'queue:failed' => ['queue:failed', [], 0, ['No failed jobs.']],
    'queue:status' => ['queue:status', [], 0, ['Queue Driver: marko/queue-rabbitmq', 'Pending Jobs: 0', 'Failed Jobs: 0']],
    'queue:retry --all' => ['queue:retry', ['--all'], 0, ['No failed jobs to retry.']],
    'queue:retry some-id' => ['queue:retry', ['some-id'], 1, ['Job some-id not found.']],
    'queue:clear' => ['queue:clear', [], 0, ['Cleared 0 jobs from queue.']],
]);
