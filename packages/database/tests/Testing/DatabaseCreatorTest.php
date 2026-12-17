<?php

declare(strict_types=1);

use Marko\Core\Environment\AppEnvironment;
use Marko\Core\Exceptions\MarkoException;
use Marko\Database\Config\DatabaseConfig;
use Marko\Database\Exceptions\DatabaseCreationException;
use Marko\Database\Testing\AbstractDatabaseCreator;

class CreatorLog
{
    /** @var list<string> */
    public array $calls = [];

    public bool $createdByOther = false;
}

readonly class RecordingDatabaseCreator extends AbstractDatabaseCreator
{
    public function __construct(
        AppEnvironment $appEnvironment,
        private CreatorLog $log,
        private bool $databaseExists = false,
        private ?Throwable $createFailure = null,
        private ?Throwable $existsFailure = null,
        private bool $otherCreatesOnFailure = false,
    ) {
        parent::__construct($appEnvironment);
    }

    protected function exists(
        DatabaseConfig $config,
    ): bool {
        $this->log->calls[] = 'exists:' . $config->database;

        if ($this->existsFailure !== null) {
            throw $this->existsFailure;
        }

        return $this->databaseExists
            || $this->log->createdByOther;
    }

    protected function create(
        DatabaseConfig $config,
    ): void {
        $this->log->calls[] = 'create:' . $config->database;

        if ($this->createFailure !== null) {
            $this->log->createdByOther = $this->otherCreatesOnFailure;

            throw $this->createFailure;
        }
    }
}

function creatorConfig(): DatabaseConfig
{
    return DatabaseConfig::fromArray([
        'driver' => 'pgsql',
        'host' => 'db.example.test',
        'port' => 5432,
        'database' => 'app_test_3',
        'username' => 'marko',
        'password' => 'secret',
    ]);
}

function testingEnvironment(): AppEnvironment
{
    return new AppEnvironment(['APP_ENV' => 'testing']);
}

it('creates a database that does not exist in a testing environment', function (): void {
    $log = new CreatorLog();
    $creator = new RecordingDatabaseCreator(testingEnvironment(), $log);

    $created = $creator->createIfMissing(creatorConfig());

    expect($created)->toBeTrue()
        ->and($log->calls)->toBe(['exists:app_test_3', 'create:app_test_3']);
});

it('leaves an existing database alone', function (): void {
    $log = new CreatorLog();
    $creator = new RecordingDatabaseCreator(testingEnvironment(), $log, databaseExists: true);

    $created = $creator->createIfMissing(creatorConfig());

    expect($created)->toBeFalse()
        ->and($log->calls)->toBe(['exists:app_test_3']);
});

it('refuses outside a testing environment without asking the server', function (array $variables, string $name): void {
    $log = new CreatorLog();
    $creator = new RecordingDatabaseCreator(new AppEnvironment($variables), $log);

    try {
        $creator->createIfMissing(creatorConfig());
        $thrown = null;
    } catch (DatabaseCreationException $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(DatabaseCreationException::class)
        ->and($thrown->getMessage())->toContain('app_test_3')->toContain($name)
        ->and($thrown->getSuggestion())->toContain('APP_ENV=testing')
        ->and($log->calls)->toBeEmpty();
})->with([
    'production' => [['APP_ENV' => 'production'], 'production'],
    'local' => [['APP_ENV' => 'local'], 'local'],
    'staging' => [['APP_ENV' => 'staging'], 'staging'],
    'unset' => [[], 'production'],
]);

it('reports the reason when the database cannot be created', function (Throwable $reason, bool $existsFails): void {
    $log = new CreatorLog();
    $creator = $existsFails
        ? new RecordingDatabaseCreator(testingEnvironment(), $log, existsFailure: $reason)
        : new RecordingDatabaseCreator(testingEnvironment(), $log, createFailure: $reason);

    try {
        $creator->createIfMissing(creatorConfig());
        $thrown = null;
    } catch (DatabaseCreationException $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(DatabaseCreationException::class)
        ->and($thrown->getMessage())
        ->toContain('app_test_3')
        ->toContain('permission denied to create database')
        ->toContain('SQLSTATE[42501]')
        ->and($thrown->getSuggestion())->toContain('create the database by hand')
        ->and($thrown->getPrevious())->toBe($reason)
        ->and($thrown->getMessage() . $thrown->getContext() . $thrown->getSuggestion())->not->toContain('secret');
})->with([
    'create fails' => [
        new MarkoException(
            message: 'Failed to connect to the database',
            context: 'SQLSTATE[42501]: permission denied to create database',
            suggestion: 'Check the credentials',
        ),
        false,
    ],
    'exists fails' => [
        new MarkoException(
            message: 'Failed to connect to the database',
            context: 'SQLSTATE[42501]: permission denied to create database',
            suggestion: 'Check the credentials',
        ),
        true,
    ],
]);

it('accepts a database another process created at the same moment', function (): void {
    $log = new CreatorLog();
    $creator = new RecordingDatabaseCreator(
        testingEnvironment(),
        $log,
        createFailure: new RuntimeException('database "app_test_3" already exists'),
        otherCreatesOnFailure: true,
    );

    $created = $creator->createIfMissing(creatorConfig());

    expect($created)->toBeFalse()
        ->and($log->calls)->toBe(['exists:app_test_3', 'create:app_test_3', 'exists:app_test_3']);
});
