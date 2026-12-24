<?php

declare(strict_types=1);

namespace Marko\Testing\Database;

use InvalidArgumentException;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Application;
use Marko\Core\Container\Container;
use Marko\Core\Contracts\ResettableInterface;
use Marko\Core\Environment\AppEnvironment;
use Marko\Core\Exceptions\ArgumentConflictException;
use Marko\Core\Exceptions\ArgumentException;
use Marko\Core\Exceptions\BindingConflictException;
use Marko\Core\Exceptions\BindingException;
use Marko\Core\Exceptions\CircularDependencyException;
use Marko\Core\Exceptions\CommandException;
use Marko\Core\Exceptions\DiscoveryCacheException;
use Marko\Core\Exceptions\EventException;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Exceptions\PreferenceConflictException;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\TransactionInterface;
use Marko\Database\Exceptions\ConfigurationException;
use Marko\Database\Exceptions\DatabaseCreationException;
use Marko\Database\Exceptions\MigrationException;
use Marko\Database\Exceptions\TransactionException;
use Marko\Database\Migration\Migrator;
use Marko\Database\Testing\DatabaseTestHelper;
use Marko\Routing\Exceptions\RouteConflictException;
use Marko\Routing\Exceptions\RouteException;
use Marko\Testing\BootedApplications;
use Marko\Testing\Console\TestConsole;
use Marko\Testing\Exceptions\DatabaseTestException;
use Marko\Testing\Http\TestClient;
use Marko\Testing\TestApplication;
use Psr\Container\ContainerExceptionInterface;
use ReflectionException;
use RuntimeException;

/**
 * A booted, migrated application for database tests, shared by every test in
 * the process.
 *
 * boot() boots the application at a base path and runs its schema migrations
 * once per process; later calls for the same path return the same instance.
 * Data migrations do not run, so a test that needs their rows inserts them
 * itself. Pair it with RefreshDatabase (a rolled-back transaction per test) or
 * TruncateDatabase (empty the entity tables).
 *
 * It refuses to run in production (an unset APP_ENV counts as production).
 * Operations that delete data (fresh: true, TruncateDatabase) run only in a
 * testing environment (testing, test).
 *
 * Under `pest --parallel` each worker has a TEST_TOKEN and gets its own
 * database, `<database>_test_<token>`, created when missing (see
 * WorkerDatabase). That needs a testing environment and a driver with a
 * database creator. TestClient::boot() always uses the configured database.
 */
class TestDatabase
{
    /**
     * The interface whose existence proves marko/database is installed.
     */
    protected const string CONNECTION_INTERFACE = ConnectionInterface::class;

    /** @var array<string, array{database: TestDatabase, fresh: bool}> */
    private static array $booted = [];

    private ?DatabaseTestHelper $helper = null;

    /**
     * Wrap an application that is already booted and migrated. Prefer boot(),
     * which also checks the environment and the driver and runs the migrations.
     *
     * @param list<string> $appliedMigrations
     */
    public function __construct(
        private readonly Application $application,
        private readonly array $appliedMigrations = [],
    ) {}

    /**
     * Boot and migrate the application at $basePath, once per process.
     *
     * With $fresh, every migration, data migrations included, is rolled back on
     * the first boot and only the schema migrations run again, so unlike
     * db:rebuild the rows of data migrations are not restored. This deletes all
     * data and runs only in a testing environment (testing, test).
     *
     * @throws DatabaseTestException|MigrationException|ConfigurationException|DatabaseCreationException|ConfigNotFoundException|InvalidArgumentException|ModuleException|CircularDependencyException|BindingConflictException|BindingException|PluginException|PreferenceConflictException|EventException|ContainerExceptionInterface|RouteException|RouteConflictException|CommandException|ReflectionException|RuntimeException|DiscoveryCacheException|ArgumentException|ArgumentConflictException
     */
    public static function boot(
        string $basePath,
        bool $fresh = false,
    ): self {
        if (!interface_exists(static::CONNECTION_INTERFACE)) {
            throw DatabaseTestException::databasePackageMissing(static::CONNECTION_INTERFACE);
        }

        $key = realpath($basePath) ?: $basePath;

        if (isset(self::$booted[$key])) {
            $database = self::$booted[$key]['database'];
            $database->assertNotProduction();

            if (self::$booted[$key]['fresh'] !== $fresh) {
                throw DatabaseTestException::conflictingFresh(basePath: $key, fresh: $fresh);
            }

            return $database;
        }

        $worker = self::workerDatabase();

        // Booting reads the project's .env, so the environment is checked after boot and before
        // anything migrates. The application is shut down after this test, even when a check
        // below refuses it. It stays usable for later tests: shutting it down only removes the
        // global error and exception handlers its boot installed.
        $application = TestApplication::boot(
            $basePath,
            $worker === null
                ? null
                : $worker->configure(...),
        );
        $booting = new self($application);
        $booting->assertNotProduction();

        if ($fresh) {
            $booting->assertDisposable('rebuild the database (fresh: true)');
        }

        $container = $application->container;

        if (
            !$container->has(ConnectionInterface::class)
            || !$container->has(TransactionInterface::class)
        ) {
            throw DatabaseTestException::noDriver($key);
        }

        $worker?->assertInUse($container);

        $migrator = $container->get(Migrator::class);

        if ($fresh) {
            $migrator->reset();
        }

        $database = new self($application, $migrator->migrate());
        self::$booted[$key] = ['database' => $database, 'fresh' => $fresh];

        return $database;
    }

    public function application(): Application
    {
        return $this->application;
    }

    /**
     * @throws ContainerExceptionInterface
     */
    public function connection(): ConnectionInterface
    {
        return $this->application->container->get(ConnectionInterface::class);
    }

    /**
     * @throws ContainerExceptionInterface
     */
    public function transaction(): TransactionInterface
    {
        return $this->application->container->get(TransactionInterface::class);
    }

    /**
     * @throws ContainerExceptionInterface
     */
    public function environment(): AppEnvironment
    {
        return $this->application->container->get(AppEnvironment::class);
    }

    /**
     * The migrations boot() applied in this process (empty when the schema was
     * already up to date).
     *
     * @return list<string>
     */
    public function appliedMigrations(): array
    {
        return $this->appliedMigrations;
    }

    /**
     * A new HTTP test client on this application. The client resets
     * request-scoped state before each request as usual, but leaves the
     * database connection alone: resetting it would roll back the test
     * transaction. Create one client per test.
     *
     * @throws ContainerExceptionInterface
     */
    public function client(): TestClient
    {
        $connections = array_filter(
            [$this->connection(), $this->transaction()],
            static fn (object $service): bool => $service instanceof ResettableInterface,
        );

        return TestClient::forApplication($this->application)->withoutResetting(...$connections);
    }

    /**
     * A new console test runner on this application. The connection stays open between runs,
     * so a command sees the rows of the test transaction.
     */
    public function console(): TestConsole
    {
        return TestConsole::forApplication($this->application);
    }

    /**
     * Replace a service of the shared application until the current test ends.
     *
     * Singletons that were already built keep the old object, so swap before the service is
     * used, and swap the singleton itself when it was already built. Do not swap
     * ConnectionInterface or TransactionInterface while RefreshDatabase is active: its rollback
     * runs before the restore and would roll back the replacement instead of the real connection.
     *
     * @throws ContainerExceptionInterface
     */
    public function swap(
        string $id,
        object $instance,
    ): void {
        $container = $this->application->container->get(Container::class);

        BootedApplications::afterTest($container->swap($id, $instance));
    }

    /**
     * Insert rows into a table with plain INSERT statements.
     *
     * @param array<array<string, mixed>> $rows
     * @throws ContainerExceptionInterface|TransactionException
     */
    public function seedTable(
        string $tableName,
        array $rows,
    ): void {
        $this->helper()->seedTable($tableName, $rows);
    }

    /**
     * @throws ContainerExceptionInterface|TransactionException
     */
    public function getTableRowCount(
        string $tableName,
    ): int {
        return $this->helper()->getTableRowCount($tableName);
    }

    /**
     * @throws DatabaseTestException|ContainerExceptionInterface
     */
    public function assertNotProduction(): void
    {
        $environment = $this->environment();

        if ($environment->isProduction()) {
            throw DatabaseTestException::productionEnvironment($environment->name());
        }
    }

    /**
     * Refuse an operation that deletes data unless the application runs in a
     * testing environment (AppEnvironment::isTesting(): testing, test).
     * Production, development, staging and any other name are refused: only a
     * testing environment shows that the database is disposable.
     *
     * @throws DatabaseTestException|ContainerExceptionInterface
     */
    public function assertDisposable(
        string $operation,
    ): void {
        $environment = $this->environment();

        if (!$environment->isTesting()) {
            throw DatabaseTestException::destructiveInEnvironment(
                operation: $operation,
                environment: $environment->name(),
            );
        }
    }

    /**
     * The database of this test worker, or null when the run is not parallel (no TEST_TOKEN).
     *
     * @throws DatabaseTestException
     */
    private static function workerDatabase(): ?WorkerDatabase
    {
        $token = getenv('TEST_TOKEN');

        if (
            $token === false
            || $token === ''
        ) {
            return null;
        }

        if (preg_match('/^[A-Za-z0-9_]+$/D', $token) !== 1) {
            throw DatabaseTestException::invalidWorkerToken($token);
        }

        return new WorkerDatabase($token);
    }

    /**
     * @throws ContainerExceptionInterface|TransactionException
     */
    private function helper(): DatabaseTestHelper
    {
        if ($this->helper !== null) {
            return $this->helper;
        }

        $connection = $this->connection();

        if (!$connection instanceof TransactionInterface) {
            throw TransactionException::connectionDoesNotSupportTransactions($connection::class);
        }

        return $this->helper = new DatabaseTestHelper($connection);
    }
}
