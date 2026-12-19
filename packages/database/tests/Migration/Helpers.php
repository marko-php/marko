<?php

declare(strict_types=1);

namespace Marko\Database\Tests\Migration;

use FilesystemIterator;
use Marko\Core\Path\ProjectPaths;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\StatementInterface;
use Marko\Database\Diff\SchemaDiff;
use Marko\Database\Diff\SqlGeneratorInterface;
use Marko\Database\Migration\MigrationGenerator;
use Marko\Database\Schema\Column;
use Marko\Database\Schema\ForeignKey;
use Marko\Database\Schema\Index;
use Marko\Database\Schema\Table;
use Marko\Testing\Fake\FakeClock;
use Psr\Clock\ClockInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Migration test helpers.
 */
final class Helpers
{
    /**
     * Recursively removes a directory and all its contents.
     */
    public static function removeDirectory(
        string $dir,
    ): void {
        if (!is_dir($dir)) {
            return;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            if ($item->isDir()) {
                rmdir($item->getRealPath());
            } else {
                unlink($item->getRealPath());
            }
        }

        rmdir($dir);
    }

    /**
     * Creates a stub SqlGeneratorInterface for testing.
     *
     * @param list<string> $upStatements SQL statements for generateUp()
     * @param list<string> $downStatements SQL statements for generateDown()
     */
    public static function createSqlGeneratorStub(
        array $upStatements = ['CREATE TABLE "posts" (id INT)'],
        array $downStatements = ['DROP TABLE "posts"'],
    ): SqlGeneratorInterface {
        return new readonly class ($upStatements, $downStatements) implements SqlGeneratorInterface
        {
            public function __construct(
                private array $upStatements,
                private array $downStatements,
            ) {}

            public function generateUp(
                SchemaDiff $diff,
            ): array {
                return $this->upStatements;
            }

            public function generateDown(
                SchemaDiff $diff,
            ): array {
                return $this->downStatements;
            }

            public function generateCreateTable(
                Table $table,
            ): string {
                return '';
            }

            public function generateDropTable(
                string $tableName,
            ): string {
                return '';
            }

            public function generateAddColumn(
                string $table,
                Column $column,
            ): string {
                return '';
            }

            public function generateDropColumn(
                string $table,
                string $columnName,
            ): string {
                return '';
            }

            public function generateModifyColumn(
                string $table,
                Column $column,
                Column $oldColumn,
            ): string {
                return '';
            }

            public function generateAddIndex(
                string $table,
                Index $index,
            ): string {
                return '';
            }

            public function generateDropIndex(
                string $table,
                string $indexName,
            ): string {
                return '';
            }

            public function generateAddForeignKey(
                string $table,
                ForeignKey $foreignKey,
            ): string {
                return '';
            }

            public function generateDropForeignKey(
                string $table,
                string $keyName,
            ): string {
                return '';
            }
        };
    }

    /**
     * Creates a standard posts table SchemaDiff for testing.
     */
    public static function createPostsTableDiff(): SchemaDiff
    {
        $table = new Table('posts', [new Column('id', 'INTEGER', primaryKey: true)]);

        return new SchemaDiff(tablesToCreate: [$table]);
    }

    /**
     * Creates a connection stub that tracks executed SQL and bindings.
     *
     * @param array<string> $executedSql Reference array to track SQL statements
     * @param array[] $executedBindings Reference array to track bindings
     */
    public static function createTrackingConnection(
        array &$executedSql,
        array &$executedBindings,
    ): ConnectionInterface {
        return new class ($executedSql, $executedBindings) implements ConnectionInterface
        {
            public function __construct(
                /** @noinspection PhpPropertyOnlyWrittenInspection - Reference property modifies external variable */
                private array &$sql,
                /** @noinspection PhpPropertyOnlyWrittenInspection - Reference property modifies external variable */
                private array &$bindings,
            ) {}

            public function connect(): void {}

            public function disconnect(): void {}

            public function isConnected(): bool
            {
                return true;
            }

            public function query(
                string $sql,
                array $bindings = [],
            ): array {
                return [];
            }

            public function execute(
                string $sql,
                array $bindings = [],
            ): int {
                $this->sql[] = $sql;
                $this->bindings[] = $bindings;

                return 1;
            }

            public function prepare(
                string $sql,
            ): StatementInterface {
                throw new RuntimeException('Not implemented');
            }

            public function lastInsertId(): int
            {
                return 1;
            }

            public function driverName(): string
            {
                return 'sqlite';
            }

            public function supportsReturning(): bool
            {
                return false;
            }

            public function quoteIdentifier(
                string $identifier,
            ): string {
                return '"' . str_replace('"', '""', $identifier) . '"';
            }
        };
    }

    /**
     * Returns basic empty migration file content for testing.
     */
    public static function getEmptyMigrationContent(): string
    {
        return <<<'PHP'
            <?php
            declare(strict_types=1);
            use Marko\Database\Connection\ConnectionInterface;
            use Marko\Database\Migration\Migration;
            return new class () extends Migration {
                public function up(ConnectionInterface $connection): void {}
                public function down(ConnectionInterface $connection): void {}
            };
            PHP;
    }

    /**
     * Returns migration file content whose up() and down() each run one statement.
     *
     * @param bool $failAfterStatement Throw after the statement ran, so the migration fails halfway
     * @param bool $withoutTransaction Mark the migration class with #[WithoutTransaction]
     * @param bool $dataMigration Extend DataMigration instead of Migration
     * @param string $attributeImport The use line of #[WithoutTransaction]; '' leaves it out
     */
    public static function getStatementMigrationContent(
        string $upStatement,
        string $downStatement = 'DROP TABLE nothing',
        bool $failAfterStatement = false,
        bool $withoutTransaction = false,
        bool $dataMigration = false,
        string $attributeImport = 'use Marko\Database\Attributes\WithoutTransaction;',
    ): string {
        $attribute = $withoutTransaction ? '#[WithoutTransaction] ' : '';
        $parent = $dataMigration ? 'DataMigration' : 'Migration';
        $failure = $failAfterStatement ? "throw new RuntimeException('boom');" : '';

        return <<<PHP
            <?php
            declare(strict_types=1);
            $attributeImport
            use Marko\Database\Connection\ConnectionInterface;
            use Marko\Database\Migration\\$parent;
            return new {$attribute}class () extends $parent {
                public function up(
                    ConnectionInterface \$connection,
                ): void {
                    \$connection->execute('$upStatement');
                    $failure
                }
                public function down(
                    ConnectionInterface \$connection,
                ): void {
                    \$connection->execute('$downStatement');
                    $failure
                }
            };
            PHP;
    }

    /**
     * Returns the content of a migration file in the namespace App\Reports, marked #[WithoutTransaction]
     * without a use line for it.
     *
     * @param string|null $className The named class the file returns; null returns an anonymous class
     */
    public static function getNamespacedMigrationContent(
        ?string $className = null,
    ): string {
        $declaration = $className === null
            ? 'return new #[WithoutTransaction] class ()'
            : "#[WithoutTransaction]\nclass $className";
        $return = $className === null ? '' : "return new $className();";
        $end = $className === null ? ';' : '';

        return <<<PHP
            <?php
            declare(strict_types=1);
            namespace App\\Reports;
            use Marko\\Database\\Connection\\ConnectionInterface;
            use Marko\\Database\\Migration\\Migration;
            $declaration extends Migration {
                public function up(
                    ConnectionInterface \$connection,
                ): void {
                    \$connection->execute('CREATE TABLE a');
                }
                public function down(
                    ConnectionInterface \$connection,
                ): void {
                    \$connection->execute('DROP TABLE a');
                }
            }$end
            $return
            PHP;
    }

    /**
     * Writes standard test migration files (first, second, third) to a directory.
     *
     * @param string $path Directory to write migration files to
     * @param string|null $content Migration content (defaults to empty migration)
     *
     * @return array{first: string, second: string, third: string} File paths written
     */
    public static function writeTestMigrationFiles(
        string $path,
        ?string $content = null,
    ): array {
        $content ??= self::getEmptyMigrationContent();

        $files = [
            'first' => $path . '/2024_01_01_000000_first.php',
            'second' => $path . '/2024_01_02_000000_second.php',
            'third' => $path . '/2024_01_03_000000_third.php',
        ];

        foreach ($files as $file) {
            file_put_contents($file, $content);
        }

        return $files;
    }

    /**
     * Generates migration files using standard posts table setup.
     *
     * @param list<string> $upStatements SQL statements for generateUp()
     * @param list<string> $downStatements SQL statements for generateDown()
     *
     * @return array{paths: list<string>, content: string|null, generator: MigrationGenerator}
     */
    public static function generateTestMigration(
        string $tempDir,
        ?SchemaDiff $diff = null,
        array $upStatements = ['CREATE TABLE "posts" (id INT)'],
        array $downStatements = ['DROP TABLE "posts"'],
        ClockInterface $clock = new FakeClock('2026-10-05 12:00:00'),
    ): array {
        $sqlGenerator = self::createSqlGeneratorStub($upStatements, $downStatements);
        $paths = new ProjectPaths($tempDir);
        $generator = new MigrationGenerator($sqlGenerator, $paths, $clock);
        $diff ??= self::createPostsTableDiff();

        $paths = $generator->generate($diff);
        $content = !empty($paths) ? file_get_contents($paths[0]) : null;

        return [
            'paths' => $paths,
            'content' => $content,
            'generator' => $generator,
        ];
    }
}
