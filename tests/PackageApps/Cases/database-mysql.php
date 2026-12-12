<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\MySql\Connection\MySqlConnection;
use Marko\Database\MySql\Exceptions\ConnectionException;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    files: [
        'config/database.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            // Nothing listens on port 1, so connecting fails at once.
            return [
                'driver' => 'mysql',
                'host' => '127.0.0.1',
                'port' => 1,
                'database' => 'package_app',
                'username' => 'package_app',
                'password' => 'secret',
            ];
            PHP,
    ],
    use: function (Application $app): void {
        // The server is not started here. The real use against a MySQL and a
        // MariaDB server is covered by the integration-services group, in
        // packages/database-mysql/tests/Integration (TransactionPrimitivesTest,
        // ConstraintViolationTest and the others).
        $connection = $app->container->get(ConnectionInterface::class);

        $failure = null;

        try {
            $connection->query('SELECT 1');
        } catch (ConnectionException $exception) {
            $failure = $exception;
        }

        expect($connection)->toBeInstanceOf(MySqlConnection::class)
            ->and($connection->driverName())->toBe('mysql')
            ->and($failure)->toBeInstanceOf(ConnectionException::class)
            ->and($failure->getMessage())->toContain("'package_app'")
            ->toContain('127.0.0.1:1');
    },
    requiresExtension: 'pdo_mysql',
);
