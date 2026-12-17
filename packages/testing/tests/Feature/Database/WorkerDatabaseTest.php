<?php

declare(strict_types=1);

use Marko\Testing\BootedApplications;
use Marko\Testing\Database\TestDatabase;
use Marko\Testing\Exceptions\DatabaseTestException;
use Marko\Testing\Exceptions\UnsupportedDatabaseTestFeatureException;

use function Marko\Testing\Tests\databaseAppPath;
use function Marko\Testing\Tests\newTemporaryDirectory;
use function Marko\Testing\Tests\removeTemporaryDirectories;
use function Marko\Testing\Tests\sqliteTables;
use function Marko\Testing\Tests\withAppEnv;
use function Marko\Testing\Tests\withTestToken;
use function Marko\Testing\Tests\workerDatabaseProject;

describe('TestDatabase with a worker token', function (): void {
    afterEach(function (): void {
        BootedApplications::shutdownAll();
        removeTemporaryDirectories();
    });

    it('migrates a separate database for each worker token, created when missing', function (): void {
        $shared = newTemporaryDirectory();
        $config = fn (): array => [
            'driver' => 'sqlite',
            'database' => "$shared/storage/app.sqlite",
            'sqlite' => ['create_if_missing' => false],
        ];

        foreach (['1', '2'] as $token) {
            withAppEnv('testing', fn () => withTestToken(
                $token,
                fn () => TestDatabase::boot(workerDatabaseProject($config)),
            ));
        }

        expect(file_exists("$shared/storage/app.sqlite"))->toBeFalse()
            ->and(sqliteTables("$shared/storage/app_test_1.sqlite"))->toContain('migrations', 'widgets')
            ->and(sqliteTables("$shared/storage/app_test_2.sqlite"))->toContain('migrations', 'widgets');
    });

    it('gives a module boot callback that queries the database the worker database', function (): void {
        $shared = newTemporaryDirectory();
        $base = workerDatabaseProject(
            fn (): array => [
                'driver' => 'sqlite',
                'database' => "$shared/app.sqlite",
                'sqlite' => ['create_if_missing' => false],
            ],
            files: [
                'app/probe/composer.json' => json_encode([
                    'name' => 'app/probe',
                    'require' => ['marko/database-sqlite' => '*'],
                    'extra' => ['marko' => ['module' => true]],
                ], JSON_THROW_ON_ERROR),
                'app/probe/module.php' => <<<'PHP'
                    <?php

                    declare(strict_types=1);

                    use Marko\Core\Container\ContainerInterface;
                    use Marko\Database\Connection\ConnectionInterface;

                    return [
                        'boot' => function (ContainerInterface $container): void {
                            $container->get(ConnectionInterface::class)->execute('CREATE TABLE boot_probe (id INTEGER)');
                        },
                    ];
                    PHP,
            ],
        );

        withAppEnv('testing', fn () => withTestToken('4', fn () => TestDatabase::boot($base)));

        expect(file_exists("$shared/app.sqlite"))->toBeFalse()
            ->and(sqliteTables("$shared/app_test_4.sqlite"))->toContain('boot_probe');
    });

    it('gives the write and read nodes of a readwrite connection the worker database', function (): void {
        $shared = newTemporaryDirectory();
        $node = fn (string $name): array => [
            'driver' => 'sqlite',
            'database' => "$shared/$name.sqlite",
            'sqlite' => ['create_if_missing' => false],
        ];
        $base = workerDatabaseProject(
            fn (): array => [
                'driver' => 'readwrite',
                'connections' => [
                    'write' => $node('write'),
                    'read' => [$node('read')],
                ],
            ],
            packages: ['database-readwrite'],
        );

        withAppEnv('testing', fn () => withTestToken('5', fn () => TestDatabase::boot($base)));

        expect(file_exists("$shared/write.sqlite"))->toBeFalse()
            ->and(file_exists("$shared/read.sqlite"))->toBeFalse()
            ->and(sqliteTables("$shared/write_test_5.sqlite"))->toContain('migrations', 'widgets')
            ->and(file_exists("$shared/read_test_5.sqlite"))->toBeTrue();
    });

    it('throws for a driver without a database creator', function (): void {
        // Forget the applications other tests booted: a booted path is not booted again.
        $booted = new ReflectionProperty(TestDatabase::class, 'booted');
        $saved = $booted->getValue();
        $booted->setValue(null, []);

        try {
            // The fixture driver has no creator and no config/database.php.
            expect(
                fn () => withAppEnv(
                    'testing',
                    fn () => withTestToken('7', fn () => TestDatabase::boot(databaseAppPath())),
                ),
            )
                ->toThrow(UnsupportedDatabaseTestFeatureException::class, 'database creator');
        } finally {
            $booted->setValue(null, $saved);
        }
    });

    it('throws before migrating when a boot callback leaves the configured database in place', function (): void {
        $shared = newTemporaryDirectory();
        $configured = var_export("$shared/app.sqlite", true);
        $base = workerDatabaseProject(
            fn (): array => [
                'driver' => 'sqlite',
                'database' => "$shared/app.sqlite",
                'sqlite' => ['create_if_missing' => false],
            ],
            files: [
                'app/reset/composer.json' => json_encode([
                    'name' => 'app/reset',
                    'require' => ['marko/database-sqlite' => '*'],
                    'extra' => ['marko' => ['module' => true]],
                ], JSON_THROW_ON_ERROR),
                'app/reset/module.php' => <<<PHP
                    <?php

                    declare(strict_types=1);

                    use Marko\\Core\\Container\\ContainerInterface;
                    use Marko\\Database\\Config\\DatabaseConfig;

                    return [
                        'boot' => function (ContainerInterface \$container): void {
                            \$container->instance(
                                DatabaseConfig::class,
                                DatabaseConfig::fromArray(['driver' => 'sqlite', 'database' => $configured]),
                            );
                        },
                    ];
                    PHP,
            ],
        );

        expect(fn () => withAppEnv('testing', fn () => withTestToken('8', fn () => TestDatabase::boot($base))))
            ->toThrow(UnsupportedDatabaseTestFeatureException::class, 'configured database')
            ->and(scandir($shared))->toBe(['.', '..', 'app_test_8.sqlite']);
    });

    it('uses the configured database without a token', function (?string $token): void {
        $shared = newTemporaryDirectory();
        $base = workerDatabaseProject(fn (): array => [
            'driver' => 'sqlite',
            'database' => "$shared/app.sqlite",
        ]);

        withAppEnv('testing', fn () => withTestToken($token, fn () => TestDatabase::boot($base)));

        expect(glob("$shared/*_test_*"))->toBeEmpty()
            ->and(sqliteTables("$shared/app.sqlite"))->toContain('migrations', 'widgets');
    })->with([
        'unset' => [null],
        'empty' => [''],
    ]);

    it(
        'throws for a token with other characters than letters, digits and underscores',
        function (string $token): void {
            $shared = newTemporaryDirectory();
            $base = workerDatabaseProject(fn (): array => [
                'driver' => 'sqlite',
                'database' => "$shared/app.sqlite",
            ]);

            expect(fn () => withAppEnv('testing', fn () => withTestToken($token, fn () => TestDatabase::boot($base))))
                ->toThrow(DatabaseTestException::class, 'letters, digits and underscores')
                ->and(scandir($shared))->toBe(['.', '..']);
        },
    )->with([
        'dash' => ['a-b'],
        'space' => ['a b'],
        'quote' => ["a'b"],
        'dot' => ['a.b'],
        'slash' => ['a/b'],
        'umlaut' => ['ä'],
    ]);

    it('throws outside a testing environment before it connects or creates anything', function (
        ?string $environment,
        string $message,
    ): void {
        $shared = newTemporaryDirectory();
        $base = workerDatabaseProject(fn (): array => [
            'driver' => 'sqlite',
            'database' => "$shared/storage/app.sqlite",
        ]);

        expect(fn () => withAppEnv($environment, fn () => withTestToken('6', fn () => TestDatabase::boot($base))))
            ->toThrow(DatabaseTestException::class, $message)
            ->and(scandir($shared))->toBe(['.', '..']);
    })->with([
        'local' => ['local', "per-worker test database in the 'local' environment"],
        'staging' => ['staging', "per-worker test database in the 'staging' environment"],
        'production' => ['production', "Refusing to run database tests in the 'production' environment"],
        'unset' => [null, "Refusing to run database tests in the 'production' environment"],
    ]);
});
