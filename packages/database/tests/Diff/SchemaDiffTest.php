<?php

declare(strict_types=1);

namespace Marko\Database\Tests\Diff;

use Marko\Database\Diff\SchemaDiff;
use Marko\Database\Diff\TableDiff;
use Marko\Database\Schema\Column;
use Marko\Database\Schema\Index;
use Marko\Database\Schema\Table;
use ReflectionClass;

describe('SchemaDiff', function (): void {
    it('creates readonly SchemaDiff value object', function (): void {
        $diff = new SchemaDiff();

        $reflection = new ReflectionClass($diff);
        expect($reflection->isReadOnly())->toBeTrue();
    });

    it('stores tables to create, drop, and alter', function (): void {
        $tableToCreate = new Table(
            'new_table',
            [new Column('id', 'INT')],
        );
        $tableToDrop = new Table(
            'old_table',
            [new Column('id', 'INT')],
        );
        $tableToAlter = new TableDiff(
            'posts',
            [new Column('slug', 'VARCHAR')],
        );

        $diff = new SchemaDiff(
            [$tableToCreate],
            [$tableToDrop],
            ['posts' => $tableToAlter],
        );

        expect($diff->tablesToCreate)
            ->toHaveCount(1)
            ->and($diff->tablesToCreate[0]->name)->toBe('new_table')
            ->and($diff->tablesToDrop)->toHaveCount(1)
            ->and($diff->tablesToDrop[0]->name)->toBe('old_table')
            ->and($diff->tablesToAlter)->toHaveKey('posts')
            ->and($diff->tablesToAlter['posts']->tableName)->toBe('posts');
    });

    it('reports isEmpty correctly', function (): void {
        $emptyDiff = new SchemaDiff();
        expect($emptyDiff->isEmpty())->toBeTrue();

        $diffWithCreate = new SchemaDiff(
            [new Table('new', [])],
        );
        expect($diffWithCreate->isEmpty())->toBeFalse();

        $diffWithDrop = new SchemaDiff(
            tablesToDrop: [new Table('old', [])],
        );
        expect($diffWithDrop->isEmpty())->toBeFalse();

        $diffWithAlter = new SchemaDiff(
            tablesToAlter: ['posts' => new TableDiff('posts')],
        );
        expect($diffWithAlter->isEmpty())->toBeFalse();
    });

    it('reports hasDestructiveChanges correctly', function (): void {
        $emptyDiff = new SchemaDiff();
        expect($emptyDiff->hasDestructiveChanges())->toBeFalse();

        $diffWithCreate = new SchemaDiff(
            [new Table('new', [])],
        );
        expect($diffWithCreate->hasDestructiveChanges())->toBeFalse();

        $diffWithDrop = new SchemaDiff(
            tablesToDrop: [new Table('old', [])],
        );
        expect($diffWithDrop->hasDestructiveChanges())->toBeTrue();

        $diffWithDestructiveAlter = new SchemaDiff(
            tablesToAlter: [
                'posts' => new TableDiff(
                    'posts',
                    columnsToDrop: [new Column('old_col', 'VARCHAR')],
                ),
            ],
        );
        expect($diffWithDestructiveAlter->hasDestructiveChanges())->toBeTrue();
    });

    it('keeps only the destructive changes in destructiveOnly()', function (): void {
        $diff = new SchemaDiff(
            [new Table('new', [])],
            [new Table('old', [])],
            [
                'posts' => new TableDiff(
                    'posts',
                    [new Column('slug', 'VARCHAR')],
                    [new Column('old_col', 'VARCHAR')],
                    indexesToDrop: [new Index('posts_old_idx', ['old_col'])],
                ),
                'tags' => new TableDiff(
                    'tags',
                    [new Column('name', 'VARCHAR')],
                ),
            ],
        );

        $destructive = $diff->destructiveOnly();

        expect($destructive->tablesToCreate)->toBe([])
            ->and($destructive->tablesToDrop)->toHaveCount(1)
            ->and(array_keys($destructive->tablesToAlter))->toBe(['posts'])
            ->and($destructive->tablesToAlter['posts']->columnsToAdd)->toBe([])
            ->and($destructive->tablesToAlter['posts']->columnsToDrop)->toHaveCount(1)
            ->and($destructive->tablesToAlter['posts']->indexesToDrop)->toHaveCount(1);
    });
});
