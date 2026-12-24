<?php

declare(strict_types=1);

namespace Marko\Database\Tests\Diff;

use Marko\Database\Diff\TableDiff;
use Marko\Database\Exceptions\MigrationException;
use Marko\Database\Schema\Column;
use Marko\Database\Schema\ForeignKey;
use Marko\Database\Schema\Index;
use Marko\Database\Schema\Table;
use ReflectionClass;

describe('TableDiff', function (): void {
    it('creates readonly TableDiff value object', function (): void {
        $diff = new TableDiff('posts');

        $reflection = new ReflectionClass($diff);
        expect($reflection->isReadOnly())->toBeTrue();
    });

    it('stores all diff components', function (): void {
        $columnsToAdd = [new Column('slug', 'VARCHAR')];
        $columnsToDrop = [new Column('old_field', 'TEXT')];
        $columnsToModify = ['title' => new Column('title', 'TEXT')];
        $indexesToAdd = [new Index('idx_slug', ['slug'])];
        $indexesToDrop = [new Index('idx_old', ['old_field'])];
        $foreignKeysToAdd = [
            new ForeignKey(
                'fk_user',
                ['user_id'],
                'users',
                ['id'],
            ),
        ];
        $foreignKeysToDrop = [
            new ForeignKey(
                'fk_old',
                ['old_id'],
                'old_table',
                ['id'],
            ),
        ];

        $diff = new TableDiff(
            'posts',
            $columnsToAdd,
            $columnsToDrop,
            $columnsToModify,
            $indexesToAdd,
            $indexesToDrop,
            $foreignKeysToAdd,
            $foreignKeysToDrop,
        );

        expect($diff->tableName)
            ->toBe('posts')
            ->and($diff->columnsToAdd)->toBe($columnsToAdd)
            ->and($diff->columnsToDrop)->toBe($columnsToDrop)
            ->and($diff->columnsToModify)->toBe($columnsToModify)
            ->and($diff->indexesToAdd)->toBe($indexesToAdd)
            ->and($diff->indexesToDrop)->toBe($indexesToDrop)
            ->and($diff->foreignKeysToAdd)->toBe($foreignKeysToAdd)
            ->and($diff->foreignKeysToDrop)->toBe($foreignKeysToDrop);
    });

    it('defaults columnsToModifyFrom to an empty array', function (): void {
        $diff = new TableDiff(
            'posts',
            columnsToModify: ['title' => new Column('title', 'TEXT')],
        );

        expect($diff->columnsToModifyFrom)->toBeEmpty();
    });

    it('returns the previous definition of a modified column', function (): void {
        $previous = new Column('title', 'VARCHAR');

        $diff = new TableDiff(
            'posts',
            columnsToModify: ['title' => new Column('title', 'TEXT')],
            columnsToModifyFrom: ['title' => $previous],
        );

        expect($diff->previousColumn('title'))->toBe($previous);
    });

    it(
        'throws a MigrationException naming the table and column when the previous definition is missing',
        function (): void {
            $diff = new TableDiff(
                'posts',
                columnsToModify: ['title' => new Column('title', 'TEXT')],
            );

            expect(fn () => $diff->previousColumn('title'))->toThrow(
                MigrationException::class,
                "Column 'posts.title' is modified, but the diff holds no previous definition for it",
            );
        },
    );

    it('reports isEmpty correctly', function (): void {
        $emptyDiff = new TableDiff('posts');
        $diffWithAddColumn = new TableDiff(
            'posts',
            [new Column('slug', 'VARCHAR')],
        );
        $diffWithDropIndex = new TableDiff(
            'posts',
            indexesToDrop: [new Index('idx_old', ['old'])],
        );

        expect($emptyDiff->isEmpty())->toBeTrue()
            ->and($diffWithAddColumn->isEmpty())->toBeFalse()
            ->and($diffWithDropIndex->isEmpty())->toBeFalse();
    });

    it('reports hasDestructiveChanges correctly', function (): void {
        $emptyDiff = new TableDiff('posts');
        $diffWithAddColumn = new TableDiff(
            'posts',
            [new Column('slug', 'VARCHAR')],
        );
        $diffWithDropColumn = new TableDiff(
            'posts',
            columnsToDrop: [new Column('old', 'VARCHAR')],
        );
        $diffWithDropIndex = new TableDiff(
            'posts',
            indexesToDrop: [new Index('idx_old', ['old'])],
        );
        $diffWithDropFk = new TableDiff(
            'posts',
            foreignKeysToDrop: [
                new ForeignKey(
                    'fk_old',
                    ['old_id'],
                    'old',
                    ['id'],
                ),
            ],
        );

        expect($emptyDiff->hasDestructiveChanges())->toBeFalse()
            ->and($diffWithAddColumn->hasDestructiveChanges())->toBeFalse()
            ->and($diffWithDropColumn->hasDestructiveChanges())->toBeTrue()
            ->and($diffWithDropIndex->hasDestructiveChanges())->toBeTrue()
            ->and($diffWithDropFk->hasDestructiveChanges())->toBeTrue();
    });

    it('returns destructive changes list', function (): void {
        $diff = new TableDiff(
            'posts',
            columnsToDrop: [new Column('old_col', 'VARCHAR')],
            indexesToDrop: [new Index('idx_old', ['old_col'])],
            foreignKeysToDrop: [
                new ForeignKey(
                    'fk_old',
                    ['old_id'],
                    'old',
                    ['id'],
                ),
            ],
        );

        $changes = $diff->getDestructiveChanges();

        expect($changes)
            ->toContain('DROP COLUMN posts.old_col')
            ->toContain('DROP INDEX posts.idx_old')
            ->toContain('DROP FOREIGN KEY posts.fk_old');
    });

    it('returns summary lines', function (): void {
        $diff = new TableDiff(
            'posts',
            [new Column('slug', 'VARCHAR')],
            columnsToModify: ['title' => new Column('title', 'TEXT')],
            indexesToAdd: [new Index('idx_slug', ['slug'])],
        );

        $lines = $diff->getSummaryLines();

        expect($lines)
            ->toContain('  Add column: slug')
            ->toContain('  Modify column: title')
            ->toContain('  Add index: idx_slug');
    });

    it('defaults the current primary key to an empty list', function (): void {
        expect(new TableDiff('posts')->currentPrimaryKey)->toBeEmpty();
    });

    it('keeps the current primary key out of isEmpty so a key alone is no change', function (): void {
        expect(new TableDiff('posts', currentPrimaryKey: ['id'])->isEmpty())->toBeTrue();
    });

    it('accepts primary key columns added to a table without a primary key', function (): void {
        $diff = new TableDiff('post_tags', [
            new Column('id', 'int', primaryKey: true, autoIncrement: true),
        ]);

        expect(fn () => $diff->assertSupportedPrimaryKeyChange('MySQL'))->not->toThrow(MigrationException::class);
    });

    it('keeps the current table and current primary key on the destructive-only diff', function (): void {
        $currentTable = new Table('posts', [new Column('id', 'int', primaryKey: true)]);
        $diff = new TableDiff(
            'posts',
            columnsToDrop: [new Column('old', 'text')],
            currentPrimaryKey: ['id'],
            currentTable: $currentTable,
        );

        $destructive = $diff->destructiveOnly();

        expect($destructive->currentTable)->toBe($currentTable)
            ->and($destructive->currentPrimaryKey)->toBe(['id']);
    });

    it('treats a diff whose only content is the current table as empty', function (): void {
        $diff = new TableDiff(
            'posts',
            currentTable: new Table('posts', [new Column('id', 'int')]),
        );

        expect($diff->isEmpty())->toBeTrue()
            ->and($diff->hasDestructiveChanges())->toBeFalse()
            ->and($diff->getDestructiveChanges())->toBeEmpty()
            ->and($diff->getSummaryLines())->toBeEmpty();
    });

    it('accepts dropping every column of the current primary key', function (): void {
        $diff = new TableDiff(
            'posts',
            columnsToDrop: [new Column('id', 'int', primaryKey: true)],
            currentPrimaryKey: ['id'],
        );

        expect(fn () => $diff->assertSupportedPrimaryKeyChange('MySQL'))->not->toThrow(MigrationException::class);
    });

    it('refuses primary key columns added to a table that already has a primary key', function (): void {
        $diff = new TableDiff(
            'posts',
            [new Column('uuid', 'uuid', primaryKey: true)],
            currentPrimaryKey: ['id'],
        );

        expect(fn () => $diff->assertSupportedPrimaryKeyChange('MySQL'))->toThrow(
            MigrationException::class,
            "Cannot add primary key column 'uuid' to table 'posts', which already has a primary key on 'id'",
        );
    });

    it('refuses a new primary key even when the diff drops the current key columns', function (): void {
        $diff = new TableDiff(
            'posts',
            [new Column('uuid', 'uuid', primaryKey: true)],
            [new Column('id', 'int', primaryKey: true)],
            currentPrimaryKey: ['id'],
        );

        expect(fn () => $diff->assertSupportedPrimaryKeyChange('PostgreSQL'))->toThrow(
            MigrationException::class,
            "Cannot add primary key column 'uuid' to table 'posts', which already has a primary key on 'id'",
        );
    });

    it('refuses dropping part of a composite primary key', function (): void {
        $diff = new TableDiff(
            'post_tags',
            columnsToDrop: [new Column('tag_id', 'int', primaryKey: true)],
            currentPrimaryKey: ['post_id', 'tag_id'],
        );

        expect(fn () => $diff->assertSupportedPrimaryKeyChange('PostgreSQL'))->toThrow(
            MigrationException::class,
            "Cannot change the primary key of column 'post_tags.tag_id' in place on PostgreSQL",
        );
    });
});
