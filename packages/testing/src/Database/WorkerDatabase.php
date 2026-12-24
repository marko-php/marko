<?php

declare(strict_types=1);

namespace Marko\Testing\Database;

use InvalidArgumentException;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Environment\AppEnvironment;
use Marko\Database\Config\DatabaseConfig;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\TransactionInterface;
use Marko\Database\Exceptions\ConfigurationException;
use Marko\Database\Exceptions\DatabaseCreationException;
use Marko\Database\Testing\DatabaseCreatorInterface;
use Marko\Testing\Config\OverridingConfigRepository;
use Marko\Testing\Exceptions\DatabaseTestException;
use Marko\Testing\Exceptions\UnsupportedDatabaseTestFeatureException;
use Psr\Container\ContainerExceptionInterface;
use ReflectionException;

/**
 * Points an application at the databases of one parallel test worker, before any module boots,
 * and creates them when they are missing.
 *
 * The configured name of every database the application connects to gets the worker's token as
 * a suffix: the one in config/database.php, and for a readwrite connection the write node and
 * every read node.
 */
class WorkerDatabase
{
    /**
     * The database name configure() gave the application, null until it has.
     */
    private ?string $databaseName = null;

    public function __construct(
        private readonly string $token,
    ) {}

    /**
     * After boot, before anything migrates: the application must still use the worker database.
     * A driver that registers itself in a boot callback was not there for configure(), and a boot
     * callback can replace DatabaseConfig; both would migrate the configured database.
     *
     * @throws UnsupportedDatabaseTestFeatureException|ContainerExceptionInterface
     */
    public function assertInUse(
        ContainerInterface $container,
    ): void {
        $actual = $container->get(DatabaseConfig::class)->database;

        if ($actual !== $this->databaseName) {
            throw DatabaseTestException::configuredDatabaseInUse(expected: $this->databaseName, actual: $actual);
        }
    }

    /**
     * @throws DatabaseTestException|ContainerExceptionInterface|ConfigNotFoundException|ConfigurationException|DatabaseCreationException|ReflectionException|InvalidArgumentException
     */
    public function configure(
        ContainerInterface $container,
    ): void {
        $this->assertTesting($container->get(AppEnvironment::class));

        if (
            !$container->has(ConnectionInterface::class)
            || !$container->has(TransactionInterface::class)
        ) {
            return;
        }

        // Before DatabaseConfig is resolved: a custom driver may have no config/database.php.
        if (!$container->has(DatabaseCreatorInterface::class)) {
            throw DatabaseTestException::noDatabaseCreator();
        }

        $config = $container->get(DatabaseConfig::class);
        $worker = $config->withDatabase($this->nameOf($config->database, $config->driver));
        $this->databaseName = $worker->database;

        $container->instance(DatabaseConfig::class, $worker);

        $repository = $this->overrideConfig($container);
        $creator = $container->get(DatabaseCreatorInterface::class);
        $creator->createIfMissing($worker);

        foreach ($this->readNodesToCreate($repository, $worker) as $readConfig) {
            $creator->createIfMissing($readConfig);
        }
    }

    /**
     * Before anything connects or creates a database: only a testing environment may.
     *
     * @throws DatabaseTestException
     */
    private function assertTesting(
        AppEnvironment $environment,
    ): void {
        if ($environment->isTesting()) {
            return;
        }

        throw $environment->isProduction()
            ? DatabaseTestException::productionEnvironment($environment->name())
            : DatabaseTestException::workerDatabaseOutsideTesting($environment->name());
    }

    /**
     * Write the worker names into the config repository, for the settings the project has.
     *
     * @throws ContainerExceptionInterface|ConfigNotFoundException|InvalidArgumentException
     */
    private function overrideConfig(
        ContainerInterface $container,
    ): ?ConfigRepositoryInterface {
        if (!$container->has(ConfigRepositoryInterface::class)) {
            return null;
        }

        $repository = $container->get(ConfigRepositoryInterface::class);
        $overrides = $this->databaseOverrides($repository, $container->get(DatabaseConfig::class)->driver);

        if ($overrides === []) {
            return $repository;
        }

        $overridden = new OverridingConfigRepository($repository, $overrides);
        $container->instance(ConfigRepositoryInterface::class, $overridden);

        return $overridden;
    }

    /**
     * @return array<string, string>
     *
     * @throws ConfigNotFoundException|InvalidArgumentException
     */
    private function databaseOverrides(
        ConfigRepositoryInterface $repository,
        string $driver,
    ): array {
        $overrides = [];

        if ($repository->has('database.database')) {
            $overrides['database.database'] = $this->nameOf($repository->getString('database.database'), $driver);
        }

        if (!$this->isReadWrite($repository)) {
            return $overrides;
        }

        $nodes = ['database.connections.write' => $this->nodeAt($repository, 'database.connections.write')];

        foreach ($this->nodeAt($repository, 'database.connections.read') as $key => $node) {
            $nodes["database.connections.read.$key"] = $node;
        }

        foreach ($nodes as $path => $node) {
            if (is_string($node['database'] ?? null)) {
                $overrides["$path.database"] = $this->nameOf($node['database'], (string) ($node['driver'] ?? ''));
            }
        }

        return $overrides;
    }

    /**
     * The read nodes that live on another database than the write node: the write node is
     * created already.
     *
     * @return list<DatabaseConfig>
     *
     * @throws ConfigNotFoundException|ConfigurationException|ReflectionException
     */
    private function readNodesToCreate(
        ?ConfigRepositoryInterface $repository,
        DatabaseConfig $write,
    ): array {
        if (
            $repository === null
            || !$this->isReadWrite($repository)
        ) {
            return [];
        }

        $configs = [];

        foreach ($this->nodeAt($repository, 'database.connections.read') as $node) {
            if (!is_string($node['database'] ?? null)) {
                continue;
            }

            $read = DatabaseConfig::fromArray($node);

            if (
                $read->host !== $write->host
                || $read->port !== $write->port
                || $read->database !== $write->database
            ) {
                $configs[] = $read;
            }
        }

        return $configs;
    }

    /**
     * @throws ConfigNotFoundException
     */
    private function isReadWrite(
        ConfigRepositoryInterface $repository,
    ): bool {
        return $repository->has('database.driver')
            && $repository->get('database.driver') === 'readwrite';
    }

    /**
     * @return array<array-key, mixed>
     *
     * @throws ConfigNotFoundException
     */
    private function nodeAt(
        ConfigRepositoryInterface $repository,
        string $path,
    ): array {
        return $repository->has($path)
            ? $repository->getArray($path)
            : [];
    }

    /**
     * @throws InvalidArgumentException
     */
    private function nameOf(
        string $database,
        string $driver,
    ): string {
        return WorkerDatabaseName::of($database, $driver, $this->token);
    }
}
