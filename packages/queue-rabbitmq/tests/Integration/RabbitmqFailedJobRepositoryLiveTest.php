<?php

declare(strict_types=1);

use Marko\Queue\Rabbitmq\RabbitmqFailedJobRepository;
use Marko\Queue\Rabbitmq\Tests\Fixtures\IntegrationRabbitmq;

/*
 * Runs RabbitmqFailedJobRepository against a real broker (see IntegrationRabbitmq for the environment
 * variables). A fresh broker here means the failed_jobs queue does not exist: it is deleted before and
 * after every test.
 */

pest()->group('integration-services');

beforeEach(function (): void {
    if (IntegrationRabbitmq::unavailable()) {
        $this->markTestSkipped(IntegrationRabbitmq::skipReason());
    }

    // Set only once a broker is there: afterEach also runs after a skip and must then do nothing
    $this->brokerAvailable = true;
    IntegrationRabbitmq::cleanUp(['failed_jobs'], []);
});

afterEach(function (): void {
    if ($this->brokerAvailable ?? false) {
        IntegrationRabbitmq::cleanUp(['failed_jobs'], []);
    }
});

it('returns no failed jobs on a fresh broker', function (): void {
    $connection = IntegrationRabbitmq::connection();

    expect(new RabbitmqFailedJobRepository($connection)->all())->toBeEmpty();

    $connection->disconnect();
});

it('counts, finds, deletes and clears nothing on a fresh broker', function (): void {
    $operations = [
        'count' => fn (RabbitmqFailedJobRepository $repository): int => $repository->count(),
        'find' => fn (RabbitmqFailedJobRepository $repository): bool => $repository->find('missing') === null,
        'delete' => fn (RabbitmqFailedJobRepository $repository): bool => $repository->delete('missing') === false,
        'clear' => fn (RabbitmqFailedJobRepository $repository): int => $repository->clear(),
    ];
    $results = [];

    foreach ($operations as $name => $operation) {
        IntegrationRabbitmq::cleanUp(['failed_jobs'], []);

        $connection = IntegrationRabbitmq::connection();
        $results[$name] = $operation(new RabbitmqFailedJobRepository($connection));
        $connection->disconnect();
    }

    expect($results)->toBe(['count' => 0, 'find' => true, 'delete' => true, 'clear' => 0]);
});
