<?php

declare(strict_types=1);

namespace Marko\Database\Tests\Schema;

use Marko\Database\Schema\Column;
use ReflectionClass;

describe('Column', function (): void {
    it('creates readonly Column class with name, type, and constraints', function (): void {
        $column = new Column(
            'email',
            'varchar',
            255,
            true,
            null,
        );

        expect($column->name)->toBe('email')
            ->and($column->type)->toBe('varchar')
            ->and($column->length)->toBe(255)
            ->and($column->nullable)->toBeTrue()
            ->and($column->default)->toBeNull();

        // Verify it's a readonly class
        $reflection = new ReflectionClass($column);
        expect($reflection->isReadOnly())->toBeTrue();
    });

    it('supports column properties: nullable, default, unique, primaryKey, autoIncrement', function (): void {
        $idColumn = new Column(
            'id',
            'int',
            primaryKey: true,
            autoIncrement: true,
        );

        expect($idColumn->primaryKey)->toBeTrue()
            ->and($idColumn->autoIncrement)->toBeTrue()
            ->and($idColumn->unique)->toBeFalse()
            ->and($idColumn->nullable)->toBeFalse();

        $slugColumn = new Column(
            'slug',
            'varchar',
            255,
            unique: true,
        );

        expect($slugColumn->unique)->toBeTrue()
            ->and($slugColumn->primaryKey)->toBeFalse();

        $statusColumn = new Column(
            'status',
            'varchar',
            default: 'draft',
        );

        expect($statusColumn->default)->toBe('draft');

        $createdColumn = new Column(
            'created_at',
            'timestamp',
            nullable: true,
            default: null,
        );

        expect($createdColumn->nullable)->toBeTrue()
            ->and($createdColumn->default)->toBeNull();
    });

    it('supports column foreign key reference with onDelete/onUpdate', function (): void {
        $column = new Column(
            'author_id',
            'int',
            references: 'users.id',
            onDelete: 'CASCADE',
            onUpdate: 'CASCADE',
        );

        expect($column->references)->toBe('users.id')
            ->and($column->onDelete)->toBe('CASCADE')
            ->and($column->onUpdate)->toBe('CASCADE');

        // Column without foreign key reference
        $simpleColumn = new Column(
            'title',
            'varchar',
        );

        expect($simpleColumn->references)->toBeNull()
            ->and($simpleColumn->onDelete)->toBeNull()
            ->and($simpleColumn->onUpdate)->toBeNull();

        // Column with reference and default actions
        $columnWithDefaults = new Column(
            'category_id',
            'int',
            references: 'categories.id',
        );

        expect($columnWithDefaults->references)->toBe('categories.id')
            ->and($columnWithDefaults->onDelete)->toBeNull()
            ->and($columnWithDefaults->onUpdate)->toBeNull();
    });

    it('provides Column::withConstraint() style methods', function (): void {
        $column = new Column('id', 'int');

        // Original column is unchanged
        $columnWithPk = $column->withPrimaryKey();
        expect($column->primaryKey)->toBeFalse()
            ->and($columnWithPk->primaryKey)->toBeTrue()
            ->and($columnWithPk->name)->toBe('id')
            ->and($columnWithPk->type)->toBe('int');

        // Chain multiple constraints
        $columnFull = $column
            ->withPrimaryKey()
            ->withAutoIncrement();
        expect($columnFull->primaryKey)->toBeTrue()
            ->and($columnFull->autoIncrement)->toBeTrue();

        // withNullable
        $emailColumn = new Column('email', 'varchar');
        $nullableEmail = $emailColumn->withNullable();
        expect($emailColumn->nullable)->toBeFalse()
            ->and($nullableEmail->nullable)->toBeTrue();

        // withUnique
        $slugColumn = new Column('slug', 'varchar');
        $uniqueSlug = $slugColumn->withUnique();
        expect($slugColumn->unique)->toBeFalse()
            ->and($uniqueSlug->unique)->toBeTrue()
            ->and($uniqueSlug->withoutUnique()->unique)->toBeFalse()
            ->and($uniqueSlug->unique)->toBeTrue();

        // withDefault
        $statusColumn = new Column('status', 'varchar');
        $statusWithDefault = $statusColumn->withDefault('draft');
        expect($statusColumn->default)->toBeNull()
            ->and($statusWithDefault->default)->toBe('draft');

        // withReference
        $authorColumn = new Column('author_id', 'int');
        $authorWithRef = $authorColumn->withReference('users.id', 'CASCADE', 'SET NULL');
        expect($authorColumn->references)->toBeNull()
            ->and($authorWithRef->references)->toBe('users.id')
            ->and($authorWithRef->onDelete)->toBe('CASCADE')
            ->and($authorWithRef->onUpdate)->toBe('SET NULL');
    });

    it('treats type comparison as case-insensitive', function (): void {
        $upper = new Column('title', 'VARCHAR', 255);
        $lower = new Column('title', 'varchar', 255);

        expect($upper->equals($lower))->toBeTrue();
    });

    it('treats enum as equivalent to varchar via type aliases', function (): void {
        $enum = new Column('status', 'enum', 20);
        $varchar = new Column('status', 'varchar', 20);

        expect($enum->equals($varchar))->toBeTrue();
    });

    it('treats datetime as equivalent to timestamp via type aliases', function (): void {
        $datetime = new Column('created_at', 'datetime');
        $timestamp = new Column('created_at', 'timestamp');

        expect($datetime->equals($timestamp))->toBeTrue();
    });

    it('treats TEXT length comparison as case-insensitive', function (): void {
        $text1 = new Column('content', 'text', null);
        $text2 = new Column('content', 'TEXT', 65535);

        // TEXT type ignores length differences
        expect($text1->equals($text2))->toBeTrue();
    });

    it('defaults nativeType, collation and onUpdateExpression to null', function (): void {
        $column = new Column('title', 'varchar');

        expect($column->nativeType)->toBeNull()
            ->and($column->collation)->toBeNull()
            ->and($column->onUpdateExpression)->toBeNull();
    });

    it('ignores native metadata when comparing columns', function (): void {
        $entity = new Column('price', 'decimal');
        $database = new Column(
            'price',
            'decimal',
            nativeType: 'decimal(12,4) unsigned',
            collation: 'utf8mb4_bin',
            onUpdateExpression: 'CURRENT_TIMESTAMP',
        );

        expect($entity->equals($database))->toBeTrue()
            ->and($database->equals($entity))->toBeTrue();
    });

    it('keeps native metadata through the with methods', function (): void {
        $column = new Column(
            'updated_at',
            'timestamp',
            nativeType: 'timestamp(3)',
            collation: 'utf8mb4_bin',
            onUpdateExpression: 'CURRENT_TIMESTAMP(3)',
        );

        $derived = [
            $column->withPrimaryKey(),
            $column->withAutoIncrement(),
            $column->withNullable(),
            $column->withUnique(),
            $column->withoutUnique(),
            $column->withDefault('CURRENT_TIMESTAMP(3)'),
            $column->withReference('users.id'),
        ];

        foreach ($derived as $copy) {
            expect($copy->nativeType)->toBe('timestamp(3)')
                ->and($copy->collation)->toBe('utf8mb4_bin')
                ->and($copy->onUpdateExpression)->toBe('CURRENT_TIMESTAMP(3)');
        }
    });

    describe('resolveAgainst', function (): void {
        it('keeps the previous length and default when the column declares none', function (): void {
            $entity = new Column('title', 'varchar', nullable: true);
            $previous = new Column('title', 'VARCHAR', 500, default: 'untitled');

            $target = $entity->resolveAgainst($previous);

            expect($target->length)->toBe(500)
                ->and($target->default)->toBe('untitled')
                ->and($target->nullable)->toBeTrue()
                ->and($target->type)->toBe('varchar');
        });

        it('keeps the declared length and default over the previous ones', function (): void {
            $entity = new Column('title', 'varchar', 100, default: 'draft');
            $previous = new Column('title', 'VARCHAR', 500, default: 'untitled');

            $target = $entity->resolveAgainst($previous);

            expect($target->length)->toBe(100)
                ->and($target->default)->toBe('draft');
        });

        it('keeps the previous nullability for an auto-increment primary key', function (): void {
            $entity = new Column(
                'id',
                'integer',
                nullable: true,
                primaryKey: true,
                autoIncrement: true,
            );
            $previous = new Column('id', 'INT', primaryKey: true, autoIncrement: true);

            expect($entity->resolveAgainst($previous)->nullable)->toBeFalse();
        });

        it('carries the previous native type, collation and on-update expression', function (): void {
            $entity = new Column('updated_at', 'timestamp', nullable: true);
            $previous = new Column(
                'updated_at',
                'TIMESTAMP',
                nativeType: 'timestamp(3)',
                collation: 'utf8mb4_bin',
                onUpdateExpression: 'CURRENT_TIMESTAMP(3)',
            );

            $target = $entity->resolveAgainst($previous);

            expect($target->nativeType)->toBe('timestamp(3)')
                ->and($target->collation)->toBe('utf8mb4_bin')
                ->and($target->onUpdateExpression)->toBe('CURRENT_TIMESTAMP(3)');
        });

        it('resolves to a column the diff considers equal to the entity column', function (): void {
            $entity = new Column('title', 'varchar', nullable: true);
            $previous = new Column('title', 'VARCHAR', 500, default: 'untitled');

            expect($entity->equals($entity->resolveAgainst($previous)))->toBeTrue();
        });
    });
});
