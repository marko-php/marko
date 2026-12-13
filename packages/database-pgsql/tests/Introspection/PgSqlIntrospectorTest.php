<?php

declare(strict_types=1);

namespace Marko\Database\PgSql\Tests\Introspection;

use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\StatementInterface;
use Marko\Database\Diff\DiffCalculator;
use Marko\Database\Introspection\IntrospectorInterface;
use Marko\Database\PgSql\Introspection\PgSqlIntrospector;
use Marko\Database\PgSql\Sql\PgSqlGenerator;
use Marko\Database\Schema\Column;
use Marko\Database\Schema\Expression;
use Marko\Database\Schema\ForeignKey;
use Marko\Database\Schema\Index;
use Marko\Database\Schema\IndexType;
use Marko\Database\Schema\Literal;
use Marko\Database\Schema\Table;
use ReflectionClass;
use RuntimeException;

describe('PgSqlIntrospector', function (): void {
    it('implements IntrospectorInterface', function (): void {
        $reflection = new ReflectionClass(PgSqlIntrospector::class);

        expect($reflection->implementsInterface(IntrospectorInterface::class))->toBeTrue();
    });

    it('reads table list from information_schema.tables', function (): void {
        $queriedSql = null;
        $queriedBindings = null;

        $connection = createTestConnection(
            function (string $sql, array $bindings) use (&$queriedSql, &$queriedBindings): array {
                $queriedSql = $sql;
                $queriedBindings = $bindings;

                return [
                    ['table_name' => 'users'],
                    ['table_name' => 'posts'],
                    ['table_name' => 'comments'],
                ];
            },
        );

        $introspector = new PgSqlIntrospector($connection);
        $tables = $introspector->getTables();

        expect($tables)->toBe(['users', 'posts', 'comments'])
            ->and($queriedSql)->toContain('information_schema.tables')
            ->and($queriedSql)->toContain('table_schema')
            ->and($queriedSql)->toContain("table_type = 'BASE TABLE'")
            ->and($queriedBindings)->toBe([null, null]);
    });

    it('reads column definitions from information_schema.columns', function (): void {
        $queries = [];

        $connection = createTestConnection(function (string $sql, array $bindings) use (&$queries): array {
            $queries[] = ['sql' => $sql, 'bindings' => $bindings];

            // Return appropriate data based on query
            if (str_contains($sql, 'information_schema.columns')) {
                return [
                    [
                        'column_name' => 'id',
                        'data_type' => 'integer',
                        'character_maximum_length' => null,
                        'is_nullable' => 'NO',
                        'column_default' => "nextval('users_id_seq'::regclass)",
                        'is_identity' => 'YES',
                        'identity_generation' => 'BY DEFAULT',
                    ],
                    [
                        'column_name' => 'name',
                        'data_type' => 'character varying',
                        'character_maximum_length' => 255,
                        'is_nullable' => 'NO',
                        'column_default' => null,
                        'is_identity' => 'NO',
                        'identity_generation' => null,
                    ],
                ];
            }

            // Primary key query
            if (
                str_contains($sql, 'pg_constraint')
                && str_contains($sql, "'p'")
            ) {
                return [['column_name' => 'id']];
            }

            // Unique constraint query
            return [];
        });

        $introspector = new PgSqlIntrospector($connection);
        $columns = $introspector->getColumns('users');

        // Verify the columns query was made
        $columnQuery = array_filter($queries, fn ($q) => str_contains($q['sql'], 'information_schema.columns'));
        expect($columnQuery)->not->toBeEmpty();

        $firstColumnQuery = array_first($columnQuery);
        expect($firstColumnQuery['bindings'])->toBe(['users', null, 'users'])
            // Verify results
            ->and($columns)->toHaveCount(2)
            ->and($columns[0])->toBeInstanceOf(Column::class)
            ->and($columns[0]->name)->toBe('id')
            ->and($columns[1]->name)->toBe('name');
    });

    it('maps PostgreSQL data types to Column value objects', function (): void {
        $connection = createTestConnection(function (string $sql): array {
            if (str_contains($sql, 'information_schema.columns')) {
                return [
                    ['column_name' => 'int_col', 'data_type' => 'integer', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'NO', 'identity_generation' => null],
                    ['column_name' => 'bigint_col', 'data_type' => 'bigint', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'NO', 'identity_generation' => null],
                    ['column_name' => 'varchar_col', 'data_type' => 'character varying', 'character_maximum_length' => 100, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'NO', 'identity_generation' => null],
                    ['column_name' => 'text_col', 'data_type' => 'text', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'NO', 'identity_generation' => null],
                    ['column_name' => 'bool_col', 'data_type' => 'boolean', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'NO', 'identity_generation' => null],
                    ['column_name' => 'timestamp_col', 'data_type' => 'timestamp without time zone', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'NO', 'identity_generation' => null],
                    ['column_name' => 'timestamptz_col', 'data_type' => 'timestamp with time zone', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'NO', 'identity_generation' => null],
                    ['column_name' => 'decimal_col', 'data_type' => 'numeric', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'NO', 'identity_generation' => null],
                    ['column_name' => 'smallint_col', 'data_type' => 'smallint', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'NO', 'identity_generation' => null],
                    ['column_name' => 'real_col', 'data_type' => 'real', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'NO', 'identity_generation' => null],
                    ['column_name' => 'double_col', 'data_type' => 'double precision', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'NO', 'identity_generation' => null],
                    ['column_name' => 'date_col', 'data_type' => 'date', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'NO', 'identity_generation' => null],
                    ['column_name' => 'time_col', 'data_type' => 'time without time zone', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'NO', 'identity_generation' => null],
                    ['column_name' => 'json_col', 'data_type' => 'json', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'NO', 'identity_generation' => null],
                    ['column_name' => 'jsonb_col', 'data_type' => 'jsonb', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'NO', 'identity_generation' => null],
                    ['column_name' => 'uuid_col', 'data_type' => 'uuid', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'NO', 'identity_generation' => null],
                    ['column_name' => 'char_col', 'data_type' => 'character', 'character_maximum_length' => 10, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'NO', 'identity_generation' => null],
                    ['column_name' => 'bytea_col', 'data_type' => 'bytea', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'NO', 'identity_generation' => null],
                ];
            }

            return [];
        });

        $introspector = new PgSqlIntrospector($connection);
        $columns = $introspector->getColumns('test_types');

        expect($columns[0]->type)->toBe('integer')
            ->and($columns[1]->type)->toBe('bigint')
            ->and($columns[2]->type)->toBe('varchar')
            ->and($columns[2]->length)->toBe(100)
            ->and($columns[3]->type)->toBe('text')
            ->and($columns[4]->type)->toBe('boolean')
            ->and($columns[5]->type)->toBe('timestamp')
            ->and($columns[6]->type)->toBe('timestamptz')
            ->and($columns[7]->type)->toBe('decimal')
            ->and($columns[8]->type)->toBe('smallint')
            ->and($columns[9]->type)->toBe('float')
            ->and($columns[10]->type)->toBe('double')
            ->and($columns[11]->type)->toBe('date')
            ->and($columns[12]->type)->toBe('time')
            ->and($columns[13]->type)->toBe('json')
            ->and($columns[14]->type)->toBe('json')
            ->and($columns[15]->type)->toBe('uuid')
            ->and($columns[16]->type)->toBe('char')
            ->and($columns[16]->length)->toBe(10)
            ->and($columns[17]->type)->toBe('blob');
    });

    it('normalises jsonb to json so introspected columns match entity-declared type', function (): void {
        $connection = createTestConnection(function (string $sql): array {
            if (str_contains($sql, 'information_schema.columns')) {
                return [
                    ['column_name' => 'data', 'data_type' => 'jsonb', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'NO', 'identity_generation' => null],
                ];
            }

            return [];
        });

        $introspector = new PgSqlIntrospector($connection);
        $columns = $introspector->getColumns('products');

        expect($columns[0]->type)->toBe('json');
    });

    it('produces no diff when entity declares json and database stores jsonb', function (): void {
        $entitySchema = [
            'products' => new Table(
                name: 'products',
                columns: [new Column(name: 'data', type: 'json')],
                indexes: [],
            ),
        ];

        $connection = createTestConnection(function (string $sql): array {
            if (str_contains($sql, 'information_schema.columns')) {
                return [
                    ['column_name' => 'data', 'data_type' => 'jsonb', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'NO', 'identity_generation' => null],
                ];
            }

            return [];
        });

        $introspector = new PgSqlIntrospector($connection);
        $databaseSchema = ['products' => $introspector->getTable('products')];

        $diff = (new DiffCalculator())->calculate($entitySchema, $databaseSchema);

        expect($diff->isEmpty())->toBeTrue();
    });

    it('detects nullable columns', function (): void {
        $connection = createTestConnection(function (string $sql): array {
            if (str_contains($sql, 'information_schema.columns')) {
                return [
                    ['column_name' => 'required_col', 'data_type' => 'character varying', 'character_maximum_length' => 255, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'NO', 'identity_generation' => null],
                    ['column_name' => 'optional_col', 'data_type' => 'character varying', 'character_maximum_length' => 255, 'is_nullable' => 'YES', 'column_default' => null, 'is_identity' => 'NO', 'identity_generation' => null],
                ];
            }

            return [];
        });

        $introspector = new PgSqlIntrospector($connection);
        $columns = $introspector->getColumns('users');

        expect($columns[0]->nullable)->toBeFalse()
            ->and($columns[1]->nullable)->toBeTrue();
    });

    it('detects default values including sequences', function (): void {
        $connection = createTestConnection(function (string $sql): array {
            if (str_contains($sql, 'information_schema.columns')) {
                return [
                    ['column_name' => 'status', 'data_type' => 'character varying', 'character_maximum_length' => 50, 'is_nullable' => 'NO', 'column_default' => "'active'::character varying", 'is_identity' => 'NO', 'identity_generation' => null],
                    ['column_name' => 'count', 'data_type' => 'integer', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => '0', 'is_identity' => 'NO', 'identity_generation' => null],
                    ['column_name' => 'created_at', 'data_type' => 'timestamp without time zone', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => 'CURRENT_TIMESTAMP', 'is_identity' => 'NO', 'identity_generation' => null],
                    ['column_name' => 'id', 'data_type' => 'integer', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => "nextval('users_id_seq'::regclass)", 'is_identity' => 'NO', 'identity_generation' => null],
                    ['column_name' => 'flag', 'data_type' => 'boolean', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => 'true', 'is_identity' => 'NO', 'identity_generation' => null],
                    ['column_name' => 'flag2', 'data_type' => 'boolean', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => 'false', 'is_identity' => 'NO', 'identity_generation' => null],
                    ['column_name' => 'price', 'data_type' => 'numeric', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => '10.50', 'is_identity' => 'NO', 'identity_generation' => null],
                ];
            }

            return [];
        });

        $introspector = new PgSqlIntrospector($connection);
        $columns = $introspector->getColumns('users');

        expect($columns[0]->default)->toBe('active')
            ->and($columns[1]->default)->toBe(0)
            ->and($columns[2]->default)->toEqual(new Expression('CURRENT_TIMESTAMP'))
            // Sequence defaults should be treated as auto_increment, not as regular defaults
            ->and($columns[3]->autoIncrement)->toBeTrue()
            ->and($columns[3]->default)->toBeNull()
            ->and($columns[4]->default)->toBeTrue()
            ->and($columns[5]->default)->toBeFalse()
            ->and($columns[6]->default)->toBe(10.50);
    });

    it('reads a function default as an expression', function (): void {
        $columns = pgsqlColumnsWithDefaults(['gen_random_uuid()'], 'uuid');

        expect($columns[0]->default)->toEqual(new Expression('gen_random_uuid()'));
    });

    it('reads CURRENT_TIMESTAMP as an expression', function (): void {
        $columns = pgsqlColumnsWithDefaults(
            ['CURRENT_TIMESTAMP', "(now() + '1 day'::interval)"],
            'timestamp without time zone',
        );

        expect($columns[0]->default)->toEqual(new Expression('CURRENT_TIMESTAMP'))
            ->and($columns[1]->default)->toEqual(new Expression("(now() + '1 day'::interval)"));
    });

    it('reads a quoted literal that looks like a function as a literal', function (): void {
        $columns = pgsqlColumnsWithDefaults(["'now()'::character varying", "'draft'::character varying"]);

        expect($columns[0]->default)->toEqual(new Literal('now()'))
            ->and($columns[1]->default)->toBe('draft');
    });

    it('unescapes doubled quotes in a string literal default', function (): void {
        $columns = pgsqlColumnsWithDefaults(["'it''s'::character varying", "('a'::text || 'b'::text)"]);

        expect($columns[0]->default)->toBe("it's")
            ->and($columns[1]->default)->toEqual(new Expression("('a'::text || 'b'::text)"));
    });

    it('reads an explicit NULL default as no default', function (): void {
        $columns = pgsqlColumnsWithDefaults(['NULL::character varying']);

        expect($columns[0]->default)->toBeNull();
    });

    it('detects serial/identity columns', function (): void {
        $connection = createTestConnection(function (string $sql): array {
            if (str_contains($sql, 'information_schema.columns')) {
                return [
                    ['column_name' => 'id', 'data_type' => 'integer', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => "nextval('users_id_seq'::regclass)", 'is_identity' => 'NO', 'identity_generation' => null],
                    ['column_name' => 'identity_id', 'data_type' => 'integer', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'YES', 'identity_generation' => 'BY DEFAULT'],
                    ['column_name' => 'always_identity_id', 'data_type' => 'bigint', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'YES', 'identity_generation' => 'ALWAYS'],
                    ['column_name' => 'name', 'data_type' => 'character varying', 'character_maximum_length' => 255, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'NO', 'identity_generation' => null],
                ];
            }

            if (
                str_contains($sql, 'pg_constraint')
                && str_contains($sql, "'p'")
            ) {
                return [['column_name' => 'id']];
            }

            return [];
        });

        $introspector = new PgSqlIntrospector($connection);
        $columns = $introspector->getColumns('users');

        expect($columns[0]->autoIncrement)->toBeTrue()
            ->and($columns[1]->autoIncrement)->toBeTrue()
            ->and($columns[2]->autoIncrement)->toBeTrue()
            ->and($columns[3]->autoIncrement)->toBeFalse();
    });

    it('reads indexes from pg_indexes', function (): void {
        $queriedSql = null;
        $queriedBindings = null;

        $connection = createTestConnection(
            function (string $sql, array $bindings) use (&$queriedSql, &$queriedBindings): array {
                if (str_contains($sql, 'pg_indexes')) {
                    $queriedSql = $sql;
                    $queriedBindings = $bindings;

                    return [
                        ['indexname' => 'users_email_idx', 'indexdef' => 'CREATE INDEX users_email_idx ON public.users USING btree (email)'],
                        ['indexname' => 'users_name_status_idx', 'indexdef' => 'CREATE INDEX users_name_status_idx ON public.users USING btree (name, status)'],
                    ];
                }

                return [];
            },
        );

        $introspector = new PgSqlIntrospector($connection);
        $indexes = $introspector->getIndexes('users');

        expect($queriedSql)->toContain('pg_indexes')
            ->and($queriedSql)->toContain('tablename')
            ->and($queriedBindings)->toBe(['users', null, 'users'])
            ->and($indexes)->toHaveCount(2)
            ->and($indexes[0])->toBeInstanceOf(Index::class)
            ->and($indexes[0]->name)->toBe('users_email_idx')
            ->and($indexes[0]->columns)->toBe(['email'])
            ->and($indexes[0]->type)->toBe(IndexType::Btree)
            ->and($indexes[1]->name)->toBe('users_name_status_idx')
            ->and($indexes[1]->columns)->toBe(['name', 'status']);
    });

    it('detects unique indexes', function (): void {
        $connection = createTestConnection(function (string $sql): array {
            if (str_contains($sql, 'pg_indexes')) {
                return [
                    ['indexname' => 'users_email_unique', 'indexdef' => 'CREATE UNIQUE INDEX users_email_unique ON public.users USING btree (email)'],
                    ['indexname' => 'users_name_idx', 'indexdef' => 'CREATE INDEX users_name_idx ON public.users USING btree (name)'],
                ];
            }

            return [];
        });

        $introspector = new PgSqlIntrospector($connection);
        $indexes = $introspector->getIndexes('users');

        expect($indexes[0]->type)->toBe(IndexType::Unique)
            ->and($indexes[1]->type)->toBe(IndexType::Btree);
    });

    it('reads the WHERE predicate of a partial index', function (): void {
        $connection = createTestConnection(function (string $sql): array {
            if (str_contains($sql, 'pg_indexes')) {
                return [
                    [
                        'indexname' => 'shows_live_idx',
                        'indexdef' => "CREATE INDEX shows_live_idx ON public.shows USING btree (status) WHERE ((status)::text = 'live'::text)",
                    ],
                    ['indexname' => 'shows_name_idx', 'indexdef' => 'CREATE INDEX shows_name_idx ON public.shows USING btree (name)'],
                ];
            }

            return [];
        });

        $indexes = new PgSqlIntrospector($connection)->getIndexes('shows');

        expect($indexes[0]->where)->toBe("(status)::text = 'live'::text")
            ->and($indexes[1]->where)->toBeNull();
    });

    it('keeps parentheses that do not wrap the whole predicate', function (): void {
        $connection = createTestConnection(function (string $sql): array {
            if (str_contains($sql, 'pg_indexes')) {
                return [
                    [
                        'indexname' => 'shows_flagged_idx',
                        'indexdef' => 'CREATE INDEX shows_flagged_idx ON public.shows USING btree (status) WHERE (a = 1) OR (b = 2)',
                    ],
                ];
            }

            return [];
        });

        $indexes = new PgSqlIntrospector($connection)->getIndexes('shows');

        expect($indexes[0]->where)->toBe('(a = 1) OR (b = 2)');
    });

    it('reads the columns of an index without the quotes PostgreSQL puts around them', function (): void {
        $connection = createTestConnection(function (string $sql): array {
            if (str_contains($sql, 'pg_indexes')) {
                return [
                    [
                        'indexname' => 'settings_group_label_index',
                        'indexdef' => 'CREATE INDEX settings_group_label_index ON public.settings USING btree ("group", "la""bel", "displayName", status)',
                    ],
                ];
            }

            return [];
        });

        $indexes = new PgSqlIntrospector($connection)->getIndexes('settings');

        expect($indexes[0]->columns)->toBe(['group', 'la"bel', 'displayName', 'status']);
    });

    it('parses columns of a partial index without the predicate', function (): void {
        $connection = createTestConnection(function (string $sql): array {
            if (str_contains($sql, 'pg_indexes')) {
                return [
                    [
                        'indexname' => 'shows_live_idx',
                        'indexdef' => 'CREATE UNIQUE INDEX shows_live_idx ON public.shows USING btree (slug, status) WHERE (deleted_at IS NULL)',
                    ],
                ];
            }

            return [];
        });

        $indexes = new PgSqlIntrospector($connection)->getIndexes('shows');

        expect($indexes[0]->columns)->toBe(['slug', 'status'])
            ->and($indexes[0]->type)->toBe(IndexType::Unique)
            ->and($indexes[0]->where)->toBe('deleted_at IS NULL');
    });

    it('produces an empty diff when the partial index already exists', function (): void {
        $entityIndex = new Index(name: 'shows_live_idx', columns: ['status'], where: "status = 'live'");
        $entitySchema = [
            'shows' => new Table(
                name: 'shows',
                columns: [new Column(name: 'status', type: 'varchar', length: 20)],
                indexes: [$entityIndex],
            ),
        ];
        $generatedSql = new PgSqlGenerator()->generateAddIndex('shows', $entityIndex);

        $connection = createTestConnection(function (string $sql): array {
            if (str_contains($sql, 'information_schema.columns')) {
                return [
                    ['column_name' => 'status', 'data_type' => 'character varying', 'character_maximum_length' => 20, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'NO', 'identity_generation' => null],
                ];
            }

            if (str_contains($sql, 'pg_indexes')) {
                return [
                    [
                        'indexname' => 'shows_live_idx',
                        'indexdef' => "CREATE INDEX shows_live_idx ON public.shows USING btree (status) WHERE ((status)::text = 'live'::text)",
                    ],
                ];
            }

            return [];
        });
        $databaseSchema = ['shows' => new PgSqlIntrospector($connection)->getTable('shows')];

        $diff = new DiffCalculator()->calculate($entitySchema, $databaseSchema);

        expect($generatedSql)->toContain("WHERE status = 'live'")
            ->and($databaseSchema['shows']->indexes[0]->where)->not->toBeNull()
            ->and($diff->isEmpty())->toBeTrue();
    });

    it('reads foreign keys from pg_constraint', function (): void {
        $queriedSql = null;
        $queriedBindings = null;

        $connection = createTestConnection(
            function (string $sql, array $bindings) use (&$queriedSql, &$queriedBindings): array {
                if (str_contains($sql, 'pg_constraint')) {
                    $queriedSql = $sql;
                    $queriedBindings = $bindings;

                    return [
                        [
                            'constraint_name' => 'posts_user_id_fkey',
                            'column_name' => 'user_id',
                            'referenced_table' => 'users',
                            'referenced_column' => 'id',
                            'delete_type' => 'c',
                            'update_type' => 'a',
                        ],
                    ];
                }

                return [];
            },
        );

        $introspector = new PgSqlIntrospector($connection);
        $foreignKeys = $introspector->getForeignKeys('posts');

        expect($queriedSql)->toContain('pg_constraint')
            ->and($queriedBindings)->toBe(['posts', null, 'posts'])
            ->and($foreignKeys)->toHaveCount(1)
            ->and($foreignKeys[0])->toBeInstanceOf(ForeignKey::class)
            ->and($foreignKeys[0]->name)->toBe('posts_user_id_fkey')
            ->and($foreignKeys[0]->columns)->toBe(['user_id'])
            ->and($foreignKeys[0]->referencedTable)->toBe('users')
            ->and($foreignKeys[0]->referencedColumns)->toBe(['id']);
    });

    it('reports the delete and update rules of a foreign key', function (): void {
        $connection = createTestConnection(function (string $sql): array {
            if (str_contains($sql, 'pg_constraint')) {
                return [
                    ['constraint_name' => 'posts_user_id_fkey', 'column_name' => 'user_id', 'referenced_table' => 'users', 'referenced_column' => 'id', 'delete_type' => 'c', 'update_type' => 'n'],
                    ['constraint_name' => 'posts_category_id_fkey', 'column_name' => 'category_id', 'referenced_table' => 'categories', 'referenced_column' => 'id', 'delete_type' => 'd', 'update_type' => 'r'],
                    ['constraint_name' => 'posts_editor_id_fkey', 'column_name' => 'editor_id', 'referenced_table' => 'users', 'referenced_column' => 'id', 'delete_type' => 'a', 'update_type' => 'a'],
                ];
            }

            return [];
        });

        $foreignKeys = new PgSqlIntrospector($connection)->getForeignKeys('posts');

        expect($foreignKeys[0]->onDelete)->toBe('CASCADE')
            ->and($foreignKeys[0]->onUpdate)->toBe('SET NULL')
            ->and($foreignKeys[1]->onDelete)->toBe('SET DEFAULT')
            ->and($foreignKeys[1]->onUpdate)->toBe('RESTRICT')
            ->and($foreignKeys[2]->onDelete)->toBe('NO ACTION')
            ->and($foreignKeys[2]->onUpdate)->toBe('NO ACTION');
    });

    it('follows the search_path when no schema is passed', function (): void {
        $queriedBindings = [];

        $connection = createTestConnection(function (string $sql, array $bindings) use (&$queriedBindings): array {
            $queriedBindings[] = $bindings;

            return [];
        });

        $introspector = new PgSqlIntrospector($connection);
        $introspector->getTables();
        $introspector->tableExists('users');
        $introspector->getTable('users');

        expect(array_merge(...$queriedBindings))->not->toContain('public');
    });

    it('filters to the schema passed to the constructor', function (): void {
        $queriedBindings = null;

        $connection = createTestConnection(function (string $sql, array $bindings) use (&$queriedBindings): array {
            if (str_contains($sql, 'information_schema.tables')) {
                $queriedBindings = $bindings;

                return [['table_name' => 'users']];
            }

            return [];
        });

        $introspector = new PgSqlIntrospector($connection, 'public');
        $tables = $introspector->getTables();

        expect($queriedBindings)->toBe(['public', 'public'])
            ->and($tables)->toBe(['users']);
    });

    it('checks table existence correctly', function (): void {
        $connection = createTestConnection(function (string $sql, array $bindings): array {
            if (
                str_contains($sql, 'information_schema.tables')
                && in_array('users', $bindings, true)
            ) {
                return [['table_name' => 'users']];
            }

            return [];
        });

        $introspector = new PgSqlIntrospector($connection);

        expect($introspector->tableExists('users'))->toBeTrue()
            ->and($introspector->tableExists('nonexistent'))->toBeFalse();
    });

    it('gets primary key columns', function (): void {
        $queriedSql = null;
        $queriedBindings = null;

        $connection = createTestConnection(
            function (string $sql, array $bindings) use (&$queriedSql, &$queriedBindings): array {
                if (str_contains($sql, 'pg_constraint')) {
                    $queriedSql = $sql;
                    $queriedBindings = $bindings;

                    return [['column_name' => 'id']];
                }

                return [];
            },
        );

        $introspector = new PgSqlIntrospector($connection);
        $primaryKey = $introspector->getPrimaryKey('users');

        expect($queriedSql)->toContain('pg_constraint')
            ->and($queriedSql)->toContain("contype = 'p'")
            ->and($queriedBindings)->toBe(['users', null, 'users'])
            ->and($primaryKey)->toBe(['id']);
    });

    it('gets composite primary key columns', function (): void {
        $connection = createTestConnection(function (string $sql): array {
            if (str_contains($sql, 'pg_constraint')) {
                return [
                    ['column_name' => 'post_id'],
                    ['column_name' => 'tag_id'],
                ];
            }

            return [];
        });

        $introspector = new PgSqlIntrospector($connection);
        $primaryKey = $introspector->getPrimaryKey('post_tags');

        expect($primaryKey)->toBe(['post_id', 'tag_id']);
    });

    it('gets full table schema', function (): void {
        $connection = createTestConnection(function (string $sql): array {
            if (str_contains($sql, 'information_schema.columns')) {
                return [
                    ['column_name' => 'id', 'data_type' => 'integer', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => "nextval('users_id_seq'::regclass)", 'is_identity' => 'NO', 'identity_generation' => null],
                    ['column_name' => 'name', 'data_type' => 'character varying', 'character_maximum_length' => 255, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'NO', 'identity_generation' => null],
                ];
            }

            if (str_contains($sql, 'pg_indexes')) {
                return [
                    ['indexname' => 'users_name_idx', 'indexdef' => 'CREATE INDEX users_name_idx ON public.users USING btree (name)'],
                ];
            }

            if (
                str_contains($sql, 'pg_constraint')
                && str_contains($sql, "'p'")
            ) {
                return [['column_name' => 'id']];
            }

            if (
                str_contains($sql, 'pg_constraint')
                && str_contains($sql, "'u'")
            ) {
                return [];
            }

            return [];
        });

        $introspector = new PgSqlIntrospector($connection);
        $table = $introspector->getTable('users');

        expect($table)->toBeInstanceOf(Table::class)
            ->and($table->name)->toBe('users')
            ->and($table->columns)->toHaveCount(2)
            ->and($table->indexes)->toHaveCount(1);
    });

    it('returns null for nonexistent table', function (): void {
        $connection = createTestConnection(function (): array {
            return [];
        });

        $introspector = new PgSqlIntrospector($connection);
        $table = $introspector->getTable('nonexistent');

        expect($table)->toBeNull();
    });

    it('handles multi-column foreign keys', function (): void {
        $connection = createTestConnection(function (string $sql): array {
            if (str_contains($sql, 'pg_constraint')) {
                return [
                    ['constraint_name' => 'order_items_fkey', 'column_name' => 'order_id', 'referenced_table' => 'orders', 'referenced_column' => 'id', 'delete_type' => 'c', 'update_type' => 'a'],
                    ['constraint_name' => 'order_items_fkey', 'column_name' => 'item_id', 'referenced_table' => 'orders', 'referenced_column' => 'item_num', 'delete_type' => 'c', 'update_type' => 'a'],
                ];
            }

            return [];
        });

        $introspector = new PgSqlIntrospector($connection);
        $foreignKeys = $introspector->getForeignKeys('order_items');

        expect($foreignKeys)->toHaveCount(1)
            ->and($foreignKeys[0]->columns)->toBe(['order_id', 'item_id'])
            ->and($foreignKeys[0]->referencedColumns)->toBe(['id', 'item_num']);
    });

    it('detects unique constraint columns', function (): void {
        $connection = createTestConnection(function (string $sql): array {
            if (str_contains($sql, 'information_schema.columns')) {
                return [
                    ['column_name' => 'id', 'data_type' => 'integer', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'NO', 'identity_generation' => null],
                    ['column_name' => 'email', 'data_type' => 'character varying', 'character_maximum_length' => 255, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'NO', 'identity_generation' => null],
                ];
            }

            if (
                str_contains($sql, 'pg_constraint')
                && str_contains($sql, "'p'")
            ) {
                return [['column_name' => 'id']];
            }

            if (
                str_contains($sql, 'pg_constraint')
                && str_contains($sql, "'u'")
            ) {
                return [['column_name' => 'email']];
            }

            return [];
        });

        $introspector = new PgSqlIntrospector($connection);
        $columns = $introspector->getColumns('users');

        expect($columns[0]->unique)->toBeFalse() // Primary key column is not marked unique separately
            ->and($columns[1]->unique)->toBeTrue(); // email has unique constraint
    });

    it('marks primary key columns correctly', function (): void {
        $connection = createTestConnection(function (string $sql): array {
            if (str_contains($sql, 'information_schema.columns')) {
                return [
                    ['column_name' => 'id', 'data_type' => 'integer', 'character_maximum_length' => null, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'NO', 'identity_generation' => null],
                    ['column_name' => 'name', 'data_type' => 'character varying', 'character_maximum_length' => 255, 'is_nullable' => 'NO', 'column_default' => null, 'is_identity' => 'NO', 'identity_generation' => null],
                ];
            }

            if (
                str_contains($sql, 'pg_constraint')
                && str_contains($sql, "'p'")
            ) {
                return [['column_name' => 'id']];
            }

            return [];
        });

        $introspector = new PgSqlIntrospector($connection);
        $columns = $introspector->getColumns('users');

        expect($columns[0]->primaryKey)->toBeTrue()
            ->and($columns[1]->primaryKey)->toBeFalse();
    });

    it('marks an index that backs a unique constraint as a constraint', function (): void {
        $connection = createTestConnection(function (string $sql): array {
            if (str_contains($sql, 'pg_indexes')) {
                return [
                    [
                        'indexname' => 'users_email_key',
                        'indexdef' => 'CREATE UNIQUE INDEX users_email_key ON public.users USING btree (email)',
                        'is_constraint' => true,
                    ],
                    [
                        'indexname' => 'users_name_unique',
                        'indexdef' => 'CREATE UNIQUE INDEX users_name_unique ON public.users USING btree (name)',
                        'is_constraint' => false,
                    ],
                ];
            }

            return [];
        });

        $indexes = new PgSqlIntrospector($connection)->getIndexes('users');

        expect($indexes[0]->constraint)->toBeTrue()
            ->and($indexes[1]->constraint)->toBeFalse();
    });

    it('asks pg_constraint which indexes back a unique constraint in the same query', function (): void {
        $queries = [];
        $connection = createTestConnection(function (string $sql) use (&$queries): array {
            $queries[] = $sql;

            return [];
        });

        new PgSqlIntrospector($connection)->getIndexes('users');
        $indexQuery = array_find($queries, static fn (string $sql): bool => str_contains($sql, 'pg_indexes'));

        expect($indexQuery)->toContain('pg_constraint')
            ->and($indexQuery)->toContain("contype = 'u'");
    });
});

/**
 * Helper function to create a test connection with a custom query callback.
 *
 * @param callable(string, array): array<array<string, mixed>> $queryCallback
 */
function createTestConnection(
    callable $queryCallback,
): ConnectionInterface {
    return new readonly class ($queryCallback) implements ConnectionInterface
    {
        /**
         * @param callable(string, array): array<array<string, mixed>> $queryCallback
         */
        public function __construct(
            private mixed $queryCallback,
        ) {}

        public function connect(): void
        {
            // No-op for test
        }

        public function disconnect(): void
        {
            // No-op for test
        }

        public function isConnected(): bool
        {
            return true;
        }

        /**
         * @return array<array<string, mixed>>
         */
        public function query(
            string $sql,
            array $bindings = [],
        ): array {
            return ($this->queryCallback)($sql, $bindings);
        }

        public function execute(
            string $sql,
            array $bindings = [],
        ): int {
            return 0;
        }

        public function prepare(
            string $sql,
        ): StatementInterface {
            throw new RuntimeException('Not implemented in test');
        }

        public function lastInsertId(): int
        {
            return 0;
        }

        public function driverName(): string
        {
            return 'pgsql';
        }

        public function supportsReturning(): bool
        {
            return true;
        }

        public function quoteIdentifier(
            string $identifier,
        ): string {
            return '"' . str_replace('"', '""', $identifier) . '"';
        }
    };
}

/**
 * The columns of a table whose columns have the given defaults, as information_schema reports them.
 *
 * @param list<string> $defaults
 * @return array<Column>
 */
function pgsqlColumnsWithDefaults(
    array $defaults,
    string $dataType = 'character varying',
): array {
    $connection = createTestConnection(function (string $sql) use ($defaults, $dataType): array {
        if (!str_contains($sql, 'information_schema.columns')) {
            return [];
        }

        return array_map(
            static fn (string $default, int $index): array => [
                'column_name' => "col_$index",
                'data_type' => $dataType,
                'character_maximum_length' => null,
                'is_nullable' => 'NO',
                'column_default' => $default,
                'is_identity' => 'NO',
                'identity_generation' => null,
            ],
            $defaults,
            array_keys($defaults),
        );
    });

    return new PgSqlIntrospector($connection)->getColumns('posts');
}
