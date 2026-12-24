<?php

declare(strict_types=1);

use Marko\Core\Exceptions\DetailedExceptionInterface;
use Marko\Core\Exceptions\UnsupportedFeatureException;
use Marko\Database\Exceptions\MigrationException;

class MigrationDetailedException extends RuntimeException implements DetailedExceptionInterface
{
    public function getContext(): string
    {
        return 'While altering the table';
    }

    public function getSuggestion(): string
    {
        return 'Grant ALTER on the table';
    }
}

describe('MigrationException', function (): void {
    it('builds an invalid migration name exception naming the rejected name', function (): void {
        $exception = MigrationException::invalidMigrationName('../../storage/uploads/shell');

        expect($exception->getMessage())
            ->toBe("Invalid migration name '../../storage/uploads/shell': names must not contain '/', '\\', '..' or "
                . 'NUL bytes')
            ->and($exception->getContext())->toContain('migrations table')
            ->and($exception->getSuggestion())->toContain('database/migrations/');
    });

    it('builds a missing previous column exception naming the table and column', function (): void {
        $exception = MigrationException::missingPreviousColumn(table: 'posts', column: 'status');

        expect($exception->getMessage())
            ->toBe("Column 'posts.status' is modified, but the diff holds no previous definition for it")
            ->and($exception->getContext())->toContain('posts.status')
            ->and($exception->getSuggestion())->toContain('columnsToModifyFrom');
    });

    it('builds a nothing to modify exception naming the table, column and driver', function (): void {
        $exception = MigrationException::nothingToModify(table: 'posts', column: 'email', driver: 'PostgreSQL');

        expect($exception->getMessage())
            ->toBe("Column 'posts.email' has no type, nullability or default change for PostgreSQL to apply")
            ->and($exception->getSuggestion())->toContain('index diff');
    });

    it('builds a column change not supported exception naming the table, column and driver', function (): void {
        $exception = MigrationException::columnChangeNotSupported(
            table: 'posts',
            column: 'id',
            driver: 'PostgreSQL',
            change: 'auto-increment',
        );

        expect($exception->getMessage())
            ->toBe("Cannot change the auto-increment of column 'posts.id' in place on PostgreSQL")
            ->and($exception->getSuggestion())->toContain('by hand');
    });

    it(
        'names the table, the existing key columns and the new key columns when a primary key already exists',
        function (): void {
            $exception = MigrationException::primaryKeyAlreadyExists(
                table: 'post_tags',
                existingColumns: ['post_id', 'tag_id'],
                newColumns: ['id'],
            );

            expect($exception->getMessage())
                ->toBe("Cannot add primary key column 'id' to table 'post_tags', which already has a primary key on "
                    . "'post_id', 'tag_id'")
                ->and($exception->getSuggestion())->toContain('by hand');
        },
    );

    it('lists every new key column when several are added to a table that has a primary key', function (): void {
        $exception = MigrationException::primaryKeyAlreadyExists(
            table: 'post_tags',
            existingColumns: ['id'],
            newColumns: ['post_id', 'tag_id'],
        );

        expect($exception->getMessage())
            ->toBe("Cannot add primary key columns 'post_id', 'tag_id' to table 'post_tags', which already has a "
                . "primary key on 'id'");
    });
    it('keeps the original exception as previous when a migration fails', function (): void {
        $original = new RuntimeException('Database error');

        $exception = MigrationException::migrationFailed(
            migrationName: '2024_01_01_000000_test',
            error: 'Database error',
            previous: $original,
        );

        expect($exception->getPrevious())->toBe($original)
            ->and($exception->getMessage())->toBe("Migration '2024_01_01_000000_test' failed: Database error");
    });

    it('uses the original exception suggestion when a failed migration carries one', function (): void {
        $original = UnsupportedFeatureException::forDriver(
            feature: 'partial indexes',
            driver: 'MySQL',
            suggestion: 'Drop the WHERE clause',
        );

        $exception = MigrationException::migrationFailed(
            migrationName: '2024_01_01_000000_test',
            error: $original->getMessage(),
            previous: $original,
        );

        expect($exception->getSuggestion())->toBe('Drop the WHERE clause');
    });

    it(
        'carries the suggestion of a previous exception that implements DetailedExceptionInterface into a MigrationException',
        function (): void {
            $exception = MigrationException::migrationFailed(
                migrationName: '2024_01_01_000000_test',
                error: 'Database error',
                previous: new MigrationDetailedException('Database error'),
            );

            expect($exception->getSuggestion())->toBe('Grant ALTER on the table');
        },
    );

    it('keeps the generic suggestion when the original exception has none', function (): void {
        $exception = MigrationException::migrationFailed(
            migrationName: '2024_01_01_000000_test',
            error: 'Database error',
            previous: new RuntimeException('Database error'),
        );

        expect($exception->getSuggestion())->toContain('Fix the migration error');
    });
});
