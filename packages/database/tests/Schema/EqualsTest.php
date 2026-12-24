<?php

declare(strict_types=1);

namespace Marko\Database\Tests\Schema;

use Marko\Database\Schema\Column;
use Marko\Database\Schema\Expression;
use Marko\Database\Schema\ForeignKey;
use Marko\Database\Schema\Index;
use Marko\Database\Schema\IndexType;
use Marko\Database\Schema\Literal;
use Marko\Database\Schema\Table;

describe('Schema Value Objects Equality', function (): void {
    it('implements equals() method for diff comparison', function (): void {
        // Column equality
        $column1 = new Column('id', 'int', primaryKey: true);
        $column2 = new Column('id', 'int', primaryKey: true);
        $column3 = new Column('id', 'bigint', primaryKey: true);
        $column4 = new Column('user_id', 'int', primaryKey: true);

        expect($column1->equals($column2))->toBeTrue()
            ->and($column1->equals($column3))->toBeFalse() // Different type
            ->and($column1->equals($column4))->toBeFalse(); // Different name

        // Column with all properties
        $fullColumn1 = new Column(
            'email',
            'varchar',
            255,
            true,
            null,
            true,
        );
        $fullColumn2 = new Column(
            'email',
            'varchar',
            255,
            true,
            null,
            true,
        );
        $fullColumn3 = new Column(
            'email',
            'varchar',
            100, // Different length
            true,
            null,
            true,
        );

        expect($fullColumn1->equals($fullColumn2))->toBeTrue()
            ->and($fullColumn1->equals($fullColumn3))->toBeFalse();

        // Index equality
        $index1 = new Index('idx_posts_slug', ['slug'], IndexType::Unique);
        $index2 = new Index('idx_posts_slug', ['slug'], IndexType::Unique);
        $index3 = new Index('idx_posts_slug', ['slug'], IndexType::Btree);
        $index4 = new Index('idx_posts_title', ['title'], IndexType::Unique);

        expect($index1->equals($index2))->toBeTrue()
            ->and($index1->equals($index3))->toBeFalse() // Different type
            ->and($index1->equals($index4))->toBeFalse(); // Different name and columns

        // ForeignKey equality
        $fk1 = new ForeignKey(
            'fk_posts_author',
            ['author_id'],
            'users',
            ['id'],
            'CASCADE',
        );
        $fk2 = new ForeignKey(
            'fk_posts_author',
            ['author_id'],
            'users',
            ['id'],
            'CASCADE',
        );
        $fk3 = new ForeignKey(
            'fk_posts_author',
            ['author_id'],
            'users',
            ['id'],
            'SET NULL', // Different action
        );

        expect($fk1->equals($fk2))->toBeTrue()
            ->and($fk1->equals($fk3))->toBeFalse();

        // Table equality
        $table1 = new Table(
            'posts',
            [
                new Column('id', 'int', primaryKey: true),
                new Column('title', 'varchar'),
            ],
            [
                new Index('idx_posts_title', ['title']),
            ],
        );
        $table2 = new Table(
            'posts',
            [
                new Column('id', 'int', primaryKey: true),
                new Column('title', 'varchar'),
            ],
            [
                new Index('idx_posts_title', ['title']),
            ],
        );
        $table3 = new Table(
            'posts',
            [
                new Column('id', 'bigint', primaryKey: true), // Different column type
                new Column('title', 'varchar'),
            ],
            [
                new Index('idx_posts_title', ['title']),
            ],
        );

        expect($table1->equals($table2))->toBeTrue()
            ->and($table1->equals($table3))->toBeFalse();
    });
});

describe('Column default equality with expressions and literals', function (): void {
    it('treats an entity expression default and the same introspected expression as equal', function (): void {
        $entity = new Column('id', 'uuid', default: new Expression('gen_random_uuid()'));
        $database = new Column('id', 'uuid', default: new Expression('gen_random_uuid()'));

        expect($entity->equals($database))->toBeTrue();
    });

    it('treats a shortcut string default and the matching introspected expression as equal', function (): void {
        $entity = new Column('created_at', 'timestamp', default: 'NOW()');
        $database = new Column('created_at', 'timestamp', default: new Expression('now()'));

        expect($entity->equals($database))->toBeTrue();
    });

    it('treats different expression defaults as different', function (): void {
        $entity = new Column('id', 'uuid', default: new Expression('gen_random_uuid()'));
        $database = new Column('id', 'uuid', default: new Expression('uuid_generate_v4()'));

        expect($entity->equals($database))->toBeFalse();
    });

    it('treats a literal default and the same plain string as equal', function (): void {
        $entity = new Column('status', 'varchar', default: new Literal('draft'));
        $database = new Column('status', 'varchar', default: 'draft');

        expect($entity->equals($database))->toBeTrue();
    });

    it('treats a literal default and an expression with the same text as different', function (): void {
        $entity = new Column('label', 'varchar', default: new Literal('now()'));
        $expression = new Column('label', 'varchar', default: new Expression('now()'));
        $shortcut = new Column('label', 'varchar', default: 'now()');

        expect($entity->equals($expression))->toBeFalse()
            ->and($entity->equals($shortcut))->toBeFalse()
            ->and($entity->equals(new Column('label', 'varchar', default: new Literal('now()'))))
            ->toBeTrue();
    });

    it('exposes a public symmetric default comparison for generators', function (): void {
        $noDefault = new Column('status', 'varchar');
        $draft = new Column('status', 'varchar', default: 'draft');

        expect($noDefault->equals($draft))->toBeTrue()
            ->and($noDefault->hasSameDefaultAs($draft))->toBeFalse()
            ->and($draft->hasSameDefaultAs($noDefault))->toBeFalse()
            ->and((new Column('at', 'timestamp', default: 'NOW()'))
                ->hasSameDefaultAs(new Column('at', 'timestamp', default: new Expression('now()'))))
            ->toBeTrue();
    });
});
