<?php

declare(strict_types=1);

namespace Marko\Database\Tests\Entity;

use Marko\Database\Entity\ColumnMetadata;
use Marko\Database\Entity\EntityMetadata;
use Marko\Database\Entity\IndexMetadata;
use Marko\Database\Entity\PropertyMetadata;

it('creates EntityMetadata class to hold parsed attribute data', function (): void {
    $columns = [
        new ColumnMetadata(
            'id',
            'INT',
            nullable: false,
            primaryKey: true,
            autoIncrement: true,
        ),
        new ColumnMetadata(
            'title',
            'VARCHAR',
            255,
            false,
        ),
    ];

    $indexes = [
        new IndexMetadata(
            ['title'],
            false,
            name: 'idx_title',
        ),
    ];

    $properties = [
        'id' => new PropertyMetadata(
            'id',
            'id',
            'int',
            isPrimaryKey: true,
            isAutoIncrement: true,
        ),
        'title' => new PropertyMetadata(
            'title',
            'title',
            'string',
        ),
    ];

    $metadata = new EntityMetadata(
        'App\Blog\Entity\Post',
        'posts',
        'id',
        $properties,
        $columns,
        $indexes,
    );

    expect($metadata->entityClass)
        ->toBe('App\Blog\Entity\Post')
        ->and($metadata->tableName)->toBe('posts')
        ->and($metadata->primaryKey)->toBe('id')
        ->and($metadata->columns)->toBe($columns)
        ->and($metadata->indexes)->toBe($indexes)
        ->and($metadata->properties)->toBe($properties);
});

it('creates ColumnMetadata with all properties', function (): void {
    $column = new ColumnMetadata(
        'user_id',
        'INT',
        nullable: true,
        default: 0,
        unique: false,
        primaryKey: false,
        autoIncrement: false,
        references: 'users.id',
        onDelete: 'CASCADE',
        onUpdate: 'CASCADE',
    );

    expect($column->name)
        ->toBe('user_id')
        ->and($column->type)->toBe('INT')
        ->and($column->length)->toBeNull()
        ->and($column->nullable)->toBeTrue()
        ->and($column->default)->toBe(0)
        ->and($column->unique)->toBeFalse()
        ->and($column->primaryKey)->toBeFalse()
        ->and($column->autoIncrement)->toBeFalse()
        ->and($column->references)->toBe('users.id')
        ->and($column->onDelete)->toBe('CASCADE')
        ->and($column->onUpdate)->toBe('CASCADE');
});

it('creates IndexMetadata with all properties', function (): void {
    $index = new IndexMetadata(
        ['name', 'email'],
        true,
        name: 'idx_name_email',
    );

    expect($index->name)
        ->toBe('idx_name_email')
        ->and($index->columns)->toBe(['name', 'email'])
        ->and($index->unique)->toBeTrue();
});

it('creates PropertyMetadata with all properties', function (): void {
    $property = new PropertyMetadata(
        'userId',
        'user_id',
        'int',
        true,
        false,
        false,
        default: 0,
    );

    expect($property->name)
        ->toBe('userId')
        ->and($property->columnName)->toBe('user_id')
        ->and($property->type)->toBe('int')
        ->and($property->nullable)->toBeTrue()
        ->and($property->isPrimaryKey)->toBeFalse()
        ->and($property->isAutoIncrement)->toBeFalse()
        ->and($property->enumClass)->toBeNull()
        ->and($property->default)->toBe(0);
});

it('gets property metadata by name', function (): void {
    $properties = [
        'id' => new PropertyMetadata(
            'id',
            'id',
            'int',
            isPrimaryKey: true,
        ),
        'title' => new PropertyMetadata(
            'title',
            'title',
            'string',
        ),
    ];

    $metadata = new EntityMetadata(
        'App\Blog\Entity\Post',
        'posts',
        'id',
        $properties,
    );

    expect($metadata->getProperty('id'))
        ->toBe($properties['id'])
        ->and($metadata->getProperty('title'))->toBe($properties['title'])
        ->and($metadata->getProperty('nonexistent'))->toBeNull();
});

it('gets primary key property metadata', function (): void {
    $idProperty = new PropertyMetadata(
        'id',
        'id',
        'int',
        isPrimaryKey: true,
    );

    $metadata = new EntityMetadata(
        'App\Blog\Entity\Post',
        'posts',
        'id',
        ['id' => $idProperty],
    );

    expect($metadata->getPrimaryKeyProperty())->toBe($idProperty);
});

it('gets column to property map', function (): void {
    $properties = [
        'userId' => new PropertyMetadata(
            'userId',
            'user_id',
            'int',
        ),
        'firstName' => new PropertyMetadata(
            'firstName',
            'first_name',
            'string',
        ),
    ];

    $metadata = new EntityMetadata(
        'App\Entity\User',
        'users',
        'userId',
        $properties,
    );

    expect($metadata->getColumnToPropertyMap())->toBe([
        'user_id' => 'userId',
        'first_name' => 'firstName',
    ]);
});

it('returns a new instance from withExtenders without mutating the original', function (): void {
    $original = new EntityMetadata(
        'App\Entity\Post',
        'posts',
        'id',
    );

    $updated = $original->withExtenders(['App\Entity\ExtPost1', 'App\Entity\ExtPost2']);

    expect($updated)->not->toBe($original)
        ->and($updated->extenders)->toBe(['App\Entity\ExtPost1', 'App\Entity\ExtPost2'])
        ->and($original->extenders)->toBeEmpty();
});

it('reports isExtended false when extenders is empty', function (): void {
    $metadata = new EntityMetadata(
        'App\Entity\Post',
        'posts',
        'id',
    );

    expect($metadata->isExtended())->toBeFalse();
});

it('reports isExtended true when extenders is non-empty', function (): void {
    $metadata = new EntityMetadata(
        'App\Entity\Post',
        'posts',
        'id',
        extenders: ['App\Entity\ExtPost1'],
    );

    expect($metadata->isExtended())->toBeTrue();
});

it('reports isExtender false when extends is null', function (): void {
    $metadata = new EntityMetadata(
        'App\Entity\Post',
        'posts',
        'id',
    );

    expect($metadata->isExtender())->toBeFalse();
});

it('reports isExtender true when extends is set', function (): void {
    $metadata = new EntityMetadata(
        'App\Entity\ExtendedPost',
        'posts',
        'id',
        extends: 'App\Entity\Post',
    );

    expect($metadata->isExtender())->toBeTrue();
});

it('accepts an extenders array', function (): void {
    $extenders = ['App\Entity\ExtPost1', 'App\Entity\ExtPost2'];

    $metadata = new EntityMetadata(
        'App\Entity\Post',
        'posts',
        'id',
        extenders: $extenders,
    );

    expect($metadata->extenders)->toBe($extenders);
});

it('accepts an extends class-string', function (): void {
    $metadata = new EntityMetadata(
        'App\Entity\ExtendedPost',
        'posts',
        'id',
        extends: 'App\Entity\Post',
    );

    expect($metadata->extends)->toBe('App\Entity\Post');
});

it('constructs with no extends and empty extenders by default', function (): void {
    $metadata = new EntityMetadata(
        'App\Entity\Post',
        'posts',
        'id',
    );

    expect($metadata->extends)
        ->toBeNull()
        ->and($metadata->extenders)->toBeEmpty();
});

it('gets property to column map', function (): void {
    $properties = [
        'userId' => new PropertyMetadata(
            'userId',
            'user_id',
            'int',
        ),
        'firstName' => new PropertyMetadata(
            'firstName',
            'first_name',
            'string',
        ),
    ];

    $metadata = new EntityMetadata(
        'App\Entity\User',
        'users',
        'userId',
        $properties,
    );

    expect($metadata->getPropertyToColumnMap())->toBe([
        'userId' => 'user_id',
        'firstName' => 'first_name',
    ]);
});
