<?php

declare(strict_types=1);

namespace Marko\Database\ReadWrite\Tests\Module;

use Marko\Core\Application;
use Marko\Database\Config\DatabaseConfig;
use Marko\Database\Connection\ConnectionFactoryInterface;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\TransactionInterface;
use Marko\Database\ReadWrite\Connection\ReadWriteConnection;
use Marko\Database\ReadWrite\Replica\RandomReplicaSelector;
use Marko\Database\ReadWrite\Replica\WeightedReplicaSelector;
use Marko\Database\Sqlite\Connection\SqliteConnection;
use Marko\Database\Sqlite\Connection\SqliteConnectionFactory;
use ReflectionClass;

/**
 * A connection factory that records every DatabaseConfig it is asked to build
 * and passes the work on to the SQLite factory.
 */
class RecordingFactory implements ConnectionFactoryInterface
{
    /** @var array<DatabaseConfig> */
    public array $receivedConfigs = [];

    public function __construct(
        private readonly SqliteConnectionFactory $inner,
    ) {}

    public function make(
        DatabaseConfig $config,
    ): ConnectionInterface {
        $this->receivedConfigs[] = $config;

        return $this->inner->make($config);
    }
}

/**
 * Build a project whose vendor/marko/* link to this monorepo, with an app module
 * holding the given classes (one class per file), so the real module.php files run.
 *
 * @param array<string, mixed> $databaseConfig The contents of config/database.php
 * @param array<string, string> $classes Class name => class body
 * @return array{base: string, namespace: string}
 */
function readWriteBootProject(
    array $databaseConfig,
    array $classes = [],
    ?string $moduleFile = null,
): array {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-readwrite-boot-' . bin2hex(random_bytes(6));
    $namespace = 'ReadWriteBoot' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app/shop/src", 0755, true);

    foreach (['core', 'clock', 'config', 'database', 'database-sqlite', 'database-readwrite'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/config/database.php",
        '<?php' . "\n\nreturn " . var_export($databaseConfig, true) . ";\n",
    );

    file_put_contents(
        "$base/app/shop/composer.json",
        json_encode([
            'name' => 'app/shop',
            'require' => ['marko/database-readwrite' => '*'],
            'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ], JSON_THROW_ON_ERROR),
    );

    foreach ($classes as $name => $body) {
        file_put_contents(
            "$base/app/shop/src/$name.php",
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace $namespace;\n\n$body\n",
        );
    }

    if ($moduleFile !== null) {
        file_put_contents("$base/app/shop/module.php", $moduleFile);
    }

    return ['base' => $base, 'namespace' => $namespace];
}

/**
 * Delete a project built by readWriteBootProject(). Symlinks are unlinked, never followed.
 */
function readWriteBootCleanup(
    string $path,
): void {
    if (
        is_link($path)
        || is_file($path)
    ) {
        unlink($path);

        return;
    }

    if (!is_dir($path)) {
        return;
    }

    foreach (scandir($path) ?: [] as $item) {
        if (
            $item !== '.'
            && $item !== '..'
        ) {
            readWriteBootCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * @return array{driver: string, database: string}
 */
function readWriteBootNode(): array
{
    return ['driver' => 'sqlite', 'database' => ':memory:'];
}

/**
 * A readwrite database config with one write node and the given read nodes.
 *
 * @param array<int, array<string, mixed>>|null $reads
 * @return array<string, mixed>
 */
function readWriteBootConfig(
    string $readStrategy = 'random',
    ?array $reads = null,
    ?string $timezone = null,
): array {
    $config = [
        'driver' => 'readwrite',
        'connections' => [
            'write' => readWriteBootNode(),
            'read' => $reads ?? [readWriteBootNode()],
            'read_strategy' => $readStrategy,
        ],
    ];

    if ($timezone !== null) {
        $config['timezone'] = $timezone;
    }

    return $config;
}

/**
 * The module.php text that makes the app use RecordingFactory as its connection factory.
 */
function readWriteBootRecordingModule(): string
{
    return <<<'PHP'
        <?php

        declare(strict_types=1);

        use Marko\Database\Connection\ConnectionFactoryInterface;
        use Marko\Database\ReadWrite\Tests\Module\RecordingFactory;

        return [
            'singletons' => [
                ConnectionFactoryInterface::class => RecordingFactory::class,
            ],
        ];
        PHP;
}

function readWriteBootSelector(
    ConnectionInterface $connection,
): object {
    return (new ReflectionClass(ReadWriteConnection::class))
        ->getProperty('replicaSelector')
        ->getValue($connection);
}

describe('module boot callback', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $this->base = null;
        $this->app = null;
    });

    afterEach(function (): void {
        $this->app?->shutdown();

        if ($this->base !== null) {
            readWriteBootCleanup($this->base);
        }

        foreach ($this->savedEnv as $key => [$env, $process]) {
            unset($_ENV[$key]);
            putenv($key);

            if ($env !== null) {
                $_ENV[$key] = $env;
            }

            if ($process !== false) {
                putenv("$key=$process");
            }
        }
    });

    it(
        'uses the Preference of ReadWriteConnection for ConnectionInterface and TransactionInterface',
        function (): void {
            $project = readWriteBootProject(readWriteBootConfig(), [
                'CustomConnection' => <<<'PHP'
                    use Marko\Core\Attributes\Preference;
                    use Marko\Database\ReadWrite\Connection\ReadWriteConnection;

                    #[Preference(replaces: ReadWriteConnection::class)]
                    class CustomConnection extends ReadWriteConnection {}
                    PHP,
            ]);
            $this->base = $project['base'];
            $this->app = Application::boot($this->base);
            $expected = $project['namespace'] . '\CustomConnection';

            expect($this->app->container->get(ConnectionInterface::class))->toBeInstanceOf($expected)
                ->and($this->app->container->get(TransactionInterface::class))->toBeInstanceOf($expected);
        },
    );

    it('uses the Preference of RandomReplicaSelector', function (): void {
        $project = readWriteBootProject(readWriteBootConfig(), [
            'CustomRandomSelector' => <<<'PHP'
                use Marko\Core\Attributes\Preference;
                use Marko\Database\ReadWrite\Replica\RandomReplicaSelector;

                #[Preference(replaces: RandomReplicaSelector::class)]
                readonly class CustomRandomSelector extends RandomReplicaSelector {}
                PHP,
        ]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $selector = readWriteBootSelector($this->app->container->get(ConnectionInterface::class));

        expect($selector)->toBeInstanceOf($project['namespace'] . '\CustomRandomSelector');
    });

    it('uses the Preference of WeightedReplicaSelector with the configured weights', function (): void {
        $project = readWriteBootProject(
            readWriteBootConfig(
                readStrategy: 'weighted',
                reads: [readWriteBootNode() + ['weight' => 3], readWriteBootNode()],
            ),
            [
                'CustomWeightedSelector' => <<<'PHP'
                    use Marko\Core\Attributes\Preference;
                    use Marko\Database\ReadWrite\Replica\WeightedReplicaSelector;

                    #[Preference(replaces: WeightedReplicaSelector::class)]
                    readonly class CustomWeightedSelector extends WeightedReplicaSelector
                    {
                        public function __construct(
                            public array $weights,
                        ) {
                            parent::__construct($weights);
                        }
                    }
                    PHP,
            ],
        );
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $selector = readWriteBootSelector($this->app->container->get(ConnectionInterface::class));

        expect($selector)->toBeInstanceOf($project['namespace'] . '\CustomWeightedSelector')
            ->and($selector->weights)->toBe([3, 1]);
    });

    it('registers one shared object for both interfaces', function (): void {
        $project = readWriteBootProject(readWriteBootConfig());
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        expect($this->app->container->get(TransactionInterface::class))
            ->toBe($this->app->container->get(ConnectionInterface::class));
    });

    it('leaves the driver\'s connection in place when the driver is not readwrite', function (): void {
        $project = readWriteBootProject(readWriteBootNode(), [
            'CustomConnection' => <<<'PHP'
                use Marko\Core\Attributes\Preference;
                use Marko\Database\ReadWrite\Connection\ReadWriteConnection;

                #[Preference(replaces: ReadWriteConnection::class)]
                class CustomConnection extends ReadWriteConnection {}
                PHP,
            'CustomRandomSelector' => <<<'PHP'
                use Marko\Core\Attributes\Preference;
                use Marko\Database\ReadWrite\Replica\RandomReplicaSelector;

                #[Preference(replaces: RandomReplicaSelector::class)]
                readonly class CustomRandomSelector extends RandomReplicaSelector {}
                PHP,
            'CustomWeightedSelector' => <<<'PHP'
                use Marko\Core\Attributes\Preference;
                use Marko\Database\ReadWrite\Replica\WeightedReplicaSelector;

                #[Preference(replaces: WeightedReplicaSelector::class)]
                readonly class CustomWeightedSelector extends WeightedReplicaSelector {}
                PHP,
        ]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        expect($this->app->container->get(ConnectionInterface::class))->toBeInstanceOf(SqliteConnection::class)
            ->and($this->app->container->get(TransactionInterface::class))->toBeInstanceOf(SqliteConnection::class);
    });

    it('keeps the connection an app registers in a later boot callback', function (): void {
        $project = readWriteBootProject(readWriteBootConfig(), moduleFile: <<<'PHP'
            <?php

            declare(strict_types=1);

            use Marko\Core\Container\ContainerInterface;
            use Marko\Database\Config\DatabaseConfig;
            use Marko\Database\Connection\ConnectionInterface;
            use Marko\Database\Connection\TransactionInterface;
            use Marko\Database\Sqlite\Connection\SqliteConnection;

            return [
                'boot' => function (ContainerInterface $container): void {
                    $connection = new SqliteConnection(
                        DatabaseConfig::fromArray(['driver' => 'sqlite', 'database' => ':memory:']),
                    );
                    $container->instance(ConnectionInterface::class, $connection);
                    $container->instance(TransactionInterface::class, $connection);
                    $container->instance('shop.connection', $connection);
                },
            ];
            PHP);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        $container = $this->app->container;

        expect($container->get(ConnectionInterface::class))->toBe($container->get('shop.connection'))
            ->and($container->get(TransactionInterface::class))->toBe($container->get('shop.connection'));
    });

    it('registers ReadWriteConnection for ConnectionInterface when driver is readwrite', function (): void {
        $project = readWriteBootProject(readWriteBootConfig());
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        expect($this->app->container->get(ConnectionInterface::class))->toBeInstanceOf(ReadWriteConnection::class);
    });

    it('registers ReadWriteConnection for TransactionInterface when driver is readwrite', function (): void {
        $project = readWriteBootProject(readWriteBootConfig());
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        expect($this->app->container->get(TransactionInterface::class))->toBeInstanceOf(ReadWriteConnection::class);
    });

    it('uses the factory to build write and replica connections', function (): void {
        $project = readWriteBootProject(readWriteBootConfig(), moduleFile: readWriteBootRecordingModule());
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $factory = $this->app->container->get(ConnectionFactoryInterface::class);

        expect($factory->receivedConfigs)->toHaveCount(2);
    });

    it('uses RandomReplicaSelector when read_strategy is random', function (): void {
        $project = readWriteBootProject(readWriteBootConfig());
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $selector = readWriteBootSelector($this->app->container->get(ConnectionInterface::class));

        expect($selector)->toBeInstanceOf(RandomReplicaSelector::class);
    });

    it('uses WeightedReplicaSelector when read_strategy is weighted', function (): void {
        $project = readWriteBootProject(readWriteBootConfig(
            readStrategy: 'weighted',
            reads: [readWriteBootNode() + ['weight' => 1], readWriteBootNode() + ['weight' => 2]],
        ));
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $selector = readWriteBootSelector($this->app->container->get(ConnectionInterface::class));

        expect($selector)->toBeInstanceOf(WeightedReplicaSelector::class);
    });

    it('builds the write and read connections with the top-level database timezone', function (): void {
        $project = readWriteBootProject(
            readWriteBootConfig(timezone: 'America/New_York'),
            moduleFile: readWriteBootRecordingModule(),
        );
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $factory = $this->app->container->get(ConnectionFactoryInterface::class);

        expect(array_map(
            static fn (DatabaseConfig $config): string => $config->timezone->getName(),
            $factory->receivedConfigs,
        ))->toBe(['America/New_York', 'America/New_York']);
    });

    it('builds the nodes in UTC when database.timezone is not set', function (): void {
        $project = readWriteBootProject(readWriteBootConfig(), moduleFile: readWriteBootRecordingModule());
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $factory = $this->app->container->get(ConnectionFactoryInterface::class);

        expect(array_map(
            static fn (DatabaseConfig $config): string => $config->timezone->getName(),
            $factory->receivedConfigs,
        ))->toBe(['UTC', 'UTC']);
    });

    it('overrides a per-node timezone with the top-level database timezone', function (): void {
        $project = readWriteBootProject(
            readWriteBootConfig(
                reads: [readWriteBootNode() + ['timezone' => 'Asia/Tokyo']],
                timezone: 'Europe/Paris',
            ),
            moduleFile: readWriteBootRecordingModule(),
        );
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $factory = $this->app->container->get(ConnectionFactoryInterface::class);

        expect($factory->receivedConfigs[1]->timezone->getName())->toBe('Europe/Paris');
    });
});
