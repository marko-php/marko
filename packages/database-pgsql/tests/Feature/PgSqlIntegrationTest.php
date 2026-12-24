<?php

declare(strict_types=1);

namespace Marko\Database\PgSql\Tests\Feature;

use Marko\Database\Diff\SchemaDiff;
use Marko\Database\Diff\TableDiff;
use Marko\Database\PgSql\Sql\PgSqlGenerator;
use Marko\Database\Schema\Column;
use Marko\Database\Schema\ForeignKey;
use Marko\Database\Schema\Index;
use Marko\Database\Schema\IndexType;
use Marko\Database\Schema\Table;

describe('PostgreSQL Integration', function (): void {
    it('generates PostgreSQL-specific CREATE TABLE syntax', function (): void {
        $generator = new PgSqlGenerator();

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

        // PostgreSQL uses double quotes for identifiers
        expect($sql)->toContain('"users"')
            ->and($sql)->toContain('"id"')
            ->and($sql)->toContain('"email"')
            // PostgreSQL uses SERIAL for auto-increment
            ->and($sql)->toContain('SERIAL')
            ->and($sql)->toContain('PRIMARY KEY');
    });

    it('generates PostgreSQL-specific data types', function (): void {
        $generator = new PgSqlGenerator();

        // Use lowercase types to trigger the type mapping
        $table = new Table(
            'test_types',
            [
                new Column('id', 'integer', primaryKey: true),
                new Column('is_active', 'boolean'),
                new Column('data', 'json'),
                new Column('created_at', 'datetime'),
                new Column('content', 'binary'),
            ],
            [],
        );

        $sql = $generator->generateCreateTable($table);

        // PostgreSQL uses native BOOLEAN
        expect($sql)->toContain('BOOLEAN')
            // PostgreSQL uses JSONB for JSON (mapped from lowercase 'json')
            ->and($sql)->toContain('JSONB')
            // PostgreSQL uses TIMESTAMP for DATETIME
            ->and($sql)->toContain('TIMESTAMP')
            // PostgreSQL uses BYTEA for binary
            ->and($sql)->toContain('BYTEA');
    });

    it('generates PostgreSQL-specific SERIAL types for auto-increment', function (): void {
        $generator = new PgSqlGenerator();

        // INT -> SERIAL
        $table1 = new Table(
            'test1',
            [
                new Column('id', 'INT', autoIncrement: true, primaryKey: true),
            ],
            [],
        );

        $sql1 = $generator->generateCreateTable($table1);

        // BIGINT -> BIGSERIAL
        $table2 = new Table(
            'test2',
            [
                new Column('id', 'bigint', autoIncrement: true, primaryKey: true),
            ],
            [],
        );

        $sql2 = $generator->generateCreateTable($table2);

        expect($sql1)->toContain('SERIAL')
            ->and($sql2)->toContain('BIGSERIAL');
    });

    it('generates PostgreSQL-specific ALTER TABLE statements', function (): void {
        $generator = new PgSqlGenerator();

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

        expect($statements)->toHaveCount(1)
            ->and($statements[0])->toContain('ALTER TABLE "users"')
            ->and($statements[0])->toContain('ADD COLUMN')
            ->and($statements[0])->toContain('"phone"');
    });

    it('generates PostgreSQL-specific index syntax', function (): void {
        $generator = new PgSqlGenerator();

        $index = new Index(
            'idx_email',
            ['email'],
            IndexType::Unique,
        );

        $sql = $generator->generateAddIndex('users', $index);

        expect($sql)->toContain('CREATE UNIQUE INDEX')
            ->and($sql)->toContain('"idx_email"')
            ->and($sql)->toContain('ON "users"');
    });

    it('generates PostgreSQL-specific DROP INDEX syntax', function (): void {
        $generator = new PgSqlGenerator();

        $sql = $generator->generateDropIndex('users', 'idx_email');

        // PostgreSQL indexes are not table-scoped
        expect($sql)->toBe('DROP INDEX "idx_email"')
            ->and($sql)->not->toContain('ON "users"');
    });

    it('generates PostgreSQL-specific foreign key syntax', function (): void {
        $generator = new PgSqlGenerator();

        $foreignKey = new ForeignKey(
            'fk_user_id',
            ['user_id'],
            'users',
            ['id'],
            'CASCADE',
            'SET NULL',
        );

        $sql = $generator->generateAddForeignKey('posts', $foreignKey);

        expect($sql)->toContain('ALTER TABLE "posts"')
            ->and($sql)->toContain('ADD CONSTRAINT "fk_user_id"')
            ->and($sql)->toContain('FOREIGN KEY ("user_id")')
            ->and($sql)->toContain('REFERENCES "users" ("id")')
            ->and($sql)->toContain('ON DELETE CASCADE')
            ->and($sql)->toContain('ON UPDATE SET NULL');
    });

    it('generates PostgreSQL-specific DROP CONSTRAINT syntax', function (): void {
        $generator = new PgSqlGenerator();

        $sql = $generator->generateDropForeignKey('posts', 'fk_user_id');

        // PostgreSQL uses DROP CONSTRAINT (not DROP FOREIGN KEY like MySQL)
        expect($sql)->toContain('ALTER TABLE "posts"')
            ->and($sql)->toContain('DROP CONSTRAINT "fk_user_id"');
    });

    it('generates complete migration with up and down', function (): void {
        $generator = new PgSqlGenerator();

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

        // PostgreSQL generates CREATE TABLE + separate CREATE INDEX statements
        expect($upStatements)->toHaveCount(2)
            ->and($upStatements[0])->toContain('CREATE TABLE "products"')
            ->and($upStatements[1])->toContain('CREATE INDEX "idx_name"')
            ->and($downStatements)->toHaveCount(1)
            ->and($downStatements[0])->toContain('DROP TABLE "products"');
    });

    it('handles nullable columns correctly', function (): void {
        $generator = new PgSqlGenerator();

        // Use 'string' type to trigger VARCHAR with length
        $table = new Table(
            'nullable_test',
            [
                new Column('id', 'integer', primaryKey: true),
                new Column('optional_field', 'string', 100, true),
                new Column('required_field', 'string', 100, false),
            ],
            [],
        );

        $sql = $generator->generateCreateTable($table);

        // Nullable columns should not have NOT NULL
        expect($sql)->toContain('"optional_field" VARCHAR(100)')
            ->and($sql)->toContain('"required_field" VARCHAR(100) NOT NULL');
    });

    it('handles default values with proper escaping', function (): void {
        $generator = new PgSqlGenerator();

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

        expect($sql)->toContain("DEFAULT 'pending'")
            ->and($sql)->toContain('DEFAULT 0')
            // PostgreSQL uses TRUE/FALSE for boolean
            ->and($sql)->toContain('DEFAULT TRUE');
    });

    it('escapes single quotes in string defaults', function (): void {
        $generator = new PgSqlGenerator();

        $table = new Table(
            'escape_test',
            [
                new Column('id', 'INT', primaryKey: true),
                new Column('description', 'VARCHAR', 100, default: "It's a test"),
            ],
            [],
        );

        $sql = $generator->generateCreateTable($table);

        // PostgreSQL escapes single quotes by doubling them
        expect($sql)->toContain("'It''s a test'");
    });
});
