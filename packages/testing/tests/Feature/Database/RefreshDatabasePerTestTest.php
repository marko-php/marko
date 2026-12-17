<?php

declare(strict_types=1);

use Marko\Database\Connection\ConnectionInterface;
use Marko\Testing\Database\RefreshDatabase;
use Marko\Testing\Database\TestDatabase;

use function Marko\Testing\Tests\removeTree;
use function Marko\Testing\Tests\setAppEnv;
use function Marko\Testing\Tests\workerDatabaseProject;

// The project must exist when the file is loaded, because perTest() gets its path now. A
// serial run loads every file first, so other files' afterAll() must not remove it, and
// the process that only collects the tests never runs afterAll(): it goes when the process ends.
$perTestProject = workerDatabaseProject(
    fn (string $base): array => [
        'driver' => 'sqlite',
        'database' => "$base/storage/app.sqlite",
    ],
    removeWithTests: false,
);
register_shutdown_function(removeTree(...), $perTestProject);
RefreshDatabase::perTest($perTestProject);

// The root phpunit.xml sets no APP_ENV, and a hook of uses() runs before the file's beforeEach().
beforeAll(function (): void {
    $GLOBALS['perTestSavedAppEnv'] = setAppEnv('testing');
});

afterAll(function (): void {
    setAppEnv($GLOBALS['perTestSavedAppEnv']);
    unset($GLOBALS['perTestSavedAppEnv']);
});

describe('RefreshDatabase::perTest()', function (): void {
    it('boots the database and opens the test transaction before each test', function (): void {
        expect($this->database)->toBeInstanceOf(TestDatabase::class)
            ->and($this->refresh)->toBeInstanceOf(RefreshDatabase::class)
            ->and($this->database->transaction()->transactionLevel())->toBe(1);
    });

    // The two tests below depend on running in this order in one process.
    it('writes a widget inside its test transaction', function (): void {
        $connection = $this->database->application()->container->get(ConnectionInterface::class);
        $connection->execute('INSERT INTO widgets (id) VALUES (1)');

        expect($connection->query('SELECT id FROM widgets'))->toHaveCount(1);
    });

    it('rolls back what a test wrote before the next test', function (): void {
        $connection = $this->database->application()->container->get(ConnectionInterface::class);

        expect($connection->query('SELECT id FROM widgets'))->toBeEmpty();
    });
});
