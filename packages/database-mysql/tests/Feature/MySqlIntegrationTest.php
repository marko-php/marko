<?php

declare(strict_types=1);

namespace Marko\Database\MySql\Tests\Feature;

use Marko\Database\Diff\SchemaDiff;
use Marko\Database\Diff\TableDiff;
use Marko\Database\MySql\Sql\MySqlGenerator;
use Marko\Database\Schema\Column;
use Marko\Database\Schema\ForeignKey;
use Marko\Database\Schema\Index;
use Marko\Database\Schema\IndexType;
use Marko\Database\Schema\Table;

describe('MySQL Integration', function (): void {
    it('generates MySQL-specific CREATE TABLE syntax', function (): void {
        $generator = new MySqlGenerator();

        $table = new Table(
            'users',
            [
                new Column(
                    'id',
                    'INT',
                    primaryKey: true,
                    autoIncrement: true,
                ),
                new Column(
                    'email',
                    'VARCHAR',
                    255,
                    unique: true,
                ),
                new Column(
                    'is_active',
                    'BOOLEAN',
                    default: true,
                ),
            ],
            [],
        );

        $sql = $generator->generateCreateTable($table);

        // MySQL uses backticks for identifiers
        expect($sql)
            ->toContain('`users`')
            ->and($sql)->toContain('`id`')
            ->and($sql)->toContain('`email`')
            ->and($sql)->toContain('AUTO_INCREMENT')
            ->and($sql)->toContain('PRIMARY KEY');
    });

    it('generates MySQL-specific data types', function (): void {
        $generator = new MySqlGenerator();

        $table = new Table(
            'test_types',
            [
                new Column('id', 'INT', primaryKey: true),
                new Column('is_active', 'BOOLEAN'),
                new Column('data', 'JSON'),
                new Column('created_at', 'DATETIME'),
            ],
            [],
        );

        $sql = $generator->generateCreateTable($table);

        // MySQL uses TINYINT(1) for boolean, supports native JSON type
        expect($sql)
            ->toContain('TINYINT(1)')
            ->and($sql)->toContain('JSON')
            ->and($sql)->toContain('DATETIME');
    });

    it('generates MySQL-specific ALTER TABLE statements', function (): void {
        $generator = new MySqlGenerator();

        $diff = new SchemaDiff(
            [],
            [],
            [
                'users' => new TableDiff(
                    'users',
                    [
                        new Column('phone', 'VARCHAR', 20),
                    ],
                    [],
                    [],
                    [],
                    [],
                    [],
                    [],
                ),
            ],
        );

        $statements = $generator->generateUp($diff);

        expect($statements)
            ->toHaveCount(1)
            ->and($statements[0])->toContain('ALTER TABLE `users`')
            ->and($statements[0])->toContain('ADD COLUMN')
            ->and($statements[0])->toContain('`phone`');
    });

    it('generates MySQL-specific index syntax', function (): void {
        $generator = new MySqlGenerator();

        $index = new Index(
            'idx_email',
            ['email'],
            IndexType::Unique,
        );

        $sql = $generator->generateAddIndex('users', $index);

        expect($sql)
            ->toContain('CREATE UNIQUE INDEX')
            ->and($sql)->toContain('`idx_email`')
            ->and($sql)->toContain('ON `users`');
    });

    it('generates MySQL-specific foreign key syntax', function (): void {
        $generator = new MySqlGenerator();

        $foreignKey = new ForeignKey(
            'fk_user_id',
            ['user_id'],
            'users',
            ['id'],
            'CASCADE',
            'SET NULL',
        );

        $sql = $generator->generateAddForeignKey('posts', $foreignKey);

        expect($sql)
            ->toContain('ALTER TABLE `posts`')
            ->and($sql)->toContain('ADD CONSTRAINT `fk_user_id`')
            ->and($sql)->toContain('FOREIGN KEY (`user_id`)')
            ->and($sql)->toContain('REFERENCES `users` (`id`)')
            ->and($sql)->toContain('ON DELETE CASCADE')
            ->and($sql)->toContain('ON UPDATE SET NULL');
    });

    it('generates MySQL-specific DROP FOREIGN KEY syntax', function (): void {
        $generator = new MySqlGenerator();

        $sql = $generator->generateDropForeignKey('posts', 'fk_user_id');

        // MySQL uses DROP FOREIGN KEY (not DROP CONSTRAINT)
        expect($sql)
            ->toContain('ALTER TABLE `posts`')
            ->and($sql)->toContain('DROP FOREIGN KEY `fk_user_id`');
    });

    it('generates complete migration with up and down', function (): void {
        $generator = new MySqlGenerator();

        $table = new Table(
            'products',
            [
                new Column('id', 'INT', primaryKey: true, autoIncrement: true),
                new Column('name', 'VARCHAR', 255),
                new Column('price', 'DECIMAL'),
                new Column('stock', 'INT', default: 0),
            ],
            [
                new Index('idx_name', ['name'], IndexType::Btree),
            ],
        );

        $diff = new SchemaDiff([$table]);

        $upStatements = $generator->generateUp($diff);
        $downStatements = $generator->generateDown($diff);

        expect($upStatements)
            ->toHaveCount(1)
            ->and($upStatements[0])->toContain('CREATE TABLE `products`')
            ->and($downStatements)->toHaveCount(1)
            ->and($downStatements[0])->toContain('DROP TABLE `products`');
    });

    it('generates MySQL-specific column modifications', function (): void {
        $generator = new MySqlGenerator();

        $oldColumn = new Column('status', 'VARCHAR', 20);
        $newColumn = new Column('status', 'VARCHAR', 50);

        $sql = $generator->generateModifyColumn('orders', $newColumn, $oldColumn);

        // MySQL uses MODIFY COLUMN
        expect($sql)
            ->toContain('ALTER TABLE `orders`')
            ->and($sql)->toContain('MODIFY COLUMN')
            ->and($sql)->toContain('`status`')
            ->and($sql)->toContain('VARCHAR(50)');
    });

    it('handles nullable columns correctly', function (): void {
        $generator = new MySqlGenerator();

        $table = new Table(
            'nullable_test',
            [
                new Column('id', 'INT', primaryKey: true),
                new Column('optional_field', 'VARCHAR', 100, true),
                new Column('required_field', 'VARCHAR', 100, false),
            ],
            [],
        );

        $sql = $generator->generateCreateTable($table);

        expect($sql)
            ->toContain('`optional_field` VARCHAR(100) NULL')
            ->and($sql)->toContain('`required_field` VARCHAR(100) NOT NULL');
    });

    it('handles default values with proper escaping', function (): void {
        $generator = new MySqlGenerator();

        $table = new Table(
            'defaults_test',
            [
                new Column('id', 'INT', primaryKey: true),
                new Column('status', 'VARCHAR', 20, default: 'pending'),
                new Column('count', 'INT', default: 0),
                new Column('is_active', 'BOOLEAN', default: true),
            ],
            [],
        );

        $sql = $generator->generateCreateTable($table);

        expect($sql)
            ->toContain("DEFAULT 'pending'")
            ->and($sql)->toContain('DEFAULT 0')
            ->and($sql)->toContain('DEFAULT 1'); // MySQL uses 1 for true
    });
});
