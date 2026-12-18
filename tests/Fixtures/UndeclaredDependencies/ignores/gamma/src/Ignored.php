<?php

declare(strict_types=1);

namespace Marko\Gamma;

use ArrayObject;
use Composer\Autoload\ClassLoader;
use Composer\InstalledVersions;
use Exception;
use PDO\Mysql;
use Pdo\Sqlite;
use PgSql\Connection;

/**
 * Mentions Psr\Clock\ClockInterface only in a comment.
 */
class Ignored
{
    private const string NAME = 'Psr\Log\LoggerInterface';

    public function uses(
        Own $own,
        Connection $connection,
        Sqlite $sqlite,
        Mysql $mysql,
    ): string {
        $loader = ClassLoader::class;

        return $loader . InstalledVersions::class . ArrayObject::class . Exception::class
            . strlen(self::NAME) . static::class . PHP_EOL . ($own === null ? 'x' : 'y');
    }
}
