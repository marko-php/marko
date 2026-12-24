<?php

declare(strict_types=1);

namespace Marko\Database\Tests\Diff;

use Marko\Database\Diff\DiffCalculator;
use Marko\Database\Diff\SchemaDiff;
use Marko\Database\Diff\TableDiff;
use Marko\Database\Schema\Column;
use Marko\Database\Schema\ForeignKey;
use Marko\Database\Schema\Index;
use Marko\Database\Schema\IndexType;
use Marko\Database\Schema\Table;

/**
 * A users table with an auto-increment id, the given column (if any) and indexes.
 *
 * @param list<Index> $indexes
 */
function uniqueDiffUsers(
    ?Column $column = null,
    array $indexes = [],
): Table {
    return new Table(
        'users',
        [
            new Column('id', 'integer', primaryKey: true, autoIncrement: true),
            ...($column !== null ? [$column] : []),
        ],
        $indexes,
    );
}

/**
 * An order_items table with plain integer columns and the given indexes and foreign keys.
 *
 * @param list<string> $columnNames
 * @param list<Index> $indexes
 * @param list<ForeignKey> $foreignKeys
 */
function foreignKeyDiffTable(
    array $columnNames,
    array $indexes = [],
    array $foreignKeys = [],
    string $name = 'order_items',
): Table {
    return new Table(
        $name,
        [
            new Column('id', 'integer', primaryKey: true, autoIncrement: true),
            ...array_map(
                static fn (string $columnName): Column => new Column($columnName, 'integer'),
                $columnNames,
            ),
        ],
        $indexes,
        $foreignKeys,
    );
}

beforeEach(function (): void {
    $this->calculator = new DiffCalculator();
});

describe('DiffCalculator', function (): void {
    it('detects new tables that need to be created', function (): void {
        $entitySchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                    new Column('title', 'VARCHAR', 255),
                ],
            ),
            'comments' => new Table(
                'comments',
                [
                    new Column('id', 'INT', primaryKey: true),
                    new Column('body', 'TEXT'),
                ],
            ),
        ];

        $databaseSchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                    new Column('title', 'VARCHAR', 255),
                ],
            ),
        ];

        $diff = $this->calculator->calculate($entitySchema, $databaseSchema);

        expect($diff)
            ->toBeInstanceOf(SchemaDiff::class)
            ->and($diff->tablesToCreate)->toHaveCount(1)
            ->and($diff->tablesToCreate[0]->name)->toBe('comments');
    });

    it('leaves non-entity tables alone (no drops for migration-only tables)', function (): void {
        $entitySchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                ],
            ),
        ];

        $databaseSchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                ],
            ),
            'legacy_table' => new Table(
                'legacy_table',
                [
                    new Column('id', 'INT', primaryKey: true),
                ],
            ),
        ];

        $diff = $this->calculator->calculate($entitySchema, $databaseSchema);

        // Tables in DB but not in entity schema are left alone
        expect($diff->tablesToDrop)->toBeEmpty();
    });

    it('detects new columns in existing tables', function (): void {
        $entitySchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                    new Column('title', 'VARCHAR', 255),
                    new Column('slug', 'VARCHAR', 255),
                ],
            ),
        ];

        $databaseSchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                    new Column('title', 'VARCHAR', 255),
                ],
            ),
        ];

        $diff = $this->calculator->calculate($entitySchema, $databaseSchema);

        expect($diff->tablesToAlter)->toHaveCount(1);

        $tableDiff = $diff->tablesToAlter['posts'];
        expect($tableDiff)
            ->toBeInstanceOf(TableDiff::class)
            ->and($tableDiff->columnsToAdd)->toHaveCount(1)
            ->and($tableDiff->columnsToAdd[0]->name)->toBe('slug');
    });

    it('detects columns that need to be dropped', function (): void {
        $entitySchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                ],
            ),
        ];

        $databaseSchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                    new Column('old_column', 'VARCHAR', 100),
                ],
            ),
        ];

        $diff = $this->calculator->calculate($entitySchema, $databaseSchema);

        expect($diff->tablesToAlter)->toHaveCount(1);

        $tableDiff = $diff->tablesToAlter['posts'];
        expect($tableDiff->columnsToDrop)
            ->toHaveCount(1)
            ->and($tableDiff->columnsToDrop[0]->name)->toBe('old_column');
    });

    it('detects column type changes', function (): void {
        $entitySchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                    new Column('views', 'BIGINT'),
                ],
            ),
        ];

        $databaseSchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                    new Column('views', 'INT'),
                ],
            ),
        ];

        $diff = $this->calculator->calculate($entitySchema, $databaseSchema);

        expect($diff->tablesToAlter)->toHaveCount(1);

        $tableDiff = $diff->tablesToAlter['posts'];
        expect($tableDiff->columnsToModify)
            ->toHaveCount(1)
            ->and($tableDiff->columnsToModify['views']->name)->toBe('views')
            ->and($tableDiff->columnsToModify['views']->type)->toBe('BIGINT');
    });

    it('detects column nullable changes', function (): void {
        $entitySchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                    new Column('bio', 'TEXT', nullable: true),
                ],
            ),
        ];

        $databaseSchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                    new Column('bio', 'TEXT', nullable: false),
                ],
            ),
        ];

        $diff = $this->calculator->calculate($entitySchema, $databaseSchema);

        expect($diff->tablesToAlter)->toHaveCount(1);

        $tableDiff = $diff->tablesToAlter['posts'];
        expect($tableDiff->columnsToModify)
            ->toHaveCount(1)
            ->and($tableDiff->columnsToModify['bio']->nullable)->toBeTrue();
    });

    it('detects column default value changes', function (): void {
        $entitySchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                    new Column('status', 'VARCHAR', default: 'published'),
                ],
            ),
        ];

        $databaseSchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                    new Column('status', 'VARCHAR', default: 'draft'),
                ],
            ),
        ];

        $diff = $this->calculator->calculate($entitySchema, $databaseSchema);

        expect($diff->tablesToAlter)->toHaveCount(1);

        $tableDiff = $diff->tablesToAlter['posts'];
        expect($tableDiff->columnsToModify)
            ->toHaveCount(1)
            ->and($tableDiff->columnsToModify['status']->default)->toBe('published');
    });

    it('puts the database column into columnsToModifyFrom for a nullability-only change', function (): void {
        $databaseColumn = new Column('bio', 'TEXT', nullable: false);

        $diff = $this->calculator->calculate(
            ['posts' => new Table('posts', [new Column('bio', 'TEXT', nullable: true)])],
            ['posts' => new Table('posts', [$databaseColumn])],
        );

        expect($diff->tablesToAlter['posts']->columnsToModifyFrom)->toBe(['bio' => $databaseColumn]);
    });

    it('puts the database column into columnsToModifyFrom for a default-only change', function (): void {
        $databaseColumn = new Column('status', 'VARCHAR', default: 'draft');

        $diff = $this->calculator->calculate(
            ['posts' => new Table(
                'posts',
                [new Column('status', 'VARCHAR', default: 'live')],
            )],
            ['posts' => new Table('posts', [$databaseColumn])],
        );

        expect($diff->tablesToAlter['posts']->columnsToModifyFrom)->toBe(['status' => $databaseColumn]);
    });

    it('keys columnsToModifyFrom by the same column names as columnsToModify', function (): void {
        $diff = $this->calculator->calculate(
            ['posts' => new Table('posts', [
                new Column('id', 'INT', primaryKey: true),
                new Column('title', 'VARCHAR', nullable: true),
                new Column('views', 'BIGINT'),
                new Column('status', 'VARCHAR', default: 'live'),
            ])],
            ['posts' => new Table('posts', [
                new Column('id', 'INT', primaryKey: true),
                new Column('title', 'VARCHAR'),
                new Column('views', 'INT'),
                new Column('status', 'VARCHAR', default: 'live'),
            ])],
        );

        $tableDiff = $diff->tablesToAlter['posts'];

        expect(array_keys($tableDiff->columnsToModifyFrom))->toBe(['title', 'views'])
            ->and(array_keys($tableDiff->columnsToModify))->toBe(['title', 'views'])
            ->and($tableDiff->columnsToModifyFrom['views']->type)->toBe('INT');
    });

    it('fills the current primary key from the database table key columns', function (): void {
        $diff = $this->calculator->calculate(
            ['post_tags' => new Table('post_tags', [
                new Column('post_id', 'INT', primaryKey: true),
                new Column('tag_id', 'INT', primaryKey: true),
                new Column('weight', 'INT'),
            ])],
            ['post_tags' => new Table('post_tags', [
                new Column('post_id', 'INT', primaryKey: true),
                new Column('tag_id', 'INT', primaryKey: true),
            ])],
        );

        expect($diff->tablesToAlter['post_tags']->currentPrimaryKey)->toBe(['post_id', 'tag_id']);
    });

    it('carries the database\'s current table on every table diff the calculator builds', function (): void {
        $databaseTable = new Table(
            'posts',
            [new Column('id', 'INT', primaryKey: true)],
            [new Index('idx_manual', ['id'])],
        );

        $diff = $this->calculator->calculate(
            ['posts' => new Table('posts', [new Column('id', 'INT', primaryKey: true)])],
            ['posts' => $databaseTable],
        );

        expect($diff->tablesToAlter['posts']->currentTable)->toBe($databaseTable);
    });

    it('detects new indexes', function (): void {
        $entitySchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                    new Column('slug', 'VARCHAR', 255),
                ],
                [
                    new Index('idx_posts_slug', ['slug'], IndexType::Unique),
                ],
            ),
        ];

        $databaseSchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                    new Column('slug', 'VARCHAR', 255),
                ],
                [],
            ),
        ];

        $diff = $this->calculator->calculate($entitySchema, $databaseSchema);

        expect($diff->tablesToAlter)->toHaveCount(1);

        $tableDiff = $diff->tablesToAlter['posts'];
        expect($tableDiff->indexesToAdd)
            ->toHaveCount(1)
            ->and($tableDiff->indexesToAdd[0]->name)->toBe('idx_posts_slug');
    });

    it('detects indexes that need to be dropped', function (): void {
        $entitySchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                ],
                [],
            ),
        ];

        $databaseSchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                ],
                [
                    new Index('idx_old', ['id']),
                ],
            ),
        ];

        $diff = $this->calculator->calculate($entitySchema, $databaseSchema);

        expect($diff->tablesToAlter)->toHaveCount(1);

        $tableDiff = $diff->tablesToAlter['posts'];
        expect($tableDiff->indexesToDrop)
            ->toHaveCount(1)
            ->and($tableDiff->indexesToDrop[0]->name)->toBe('idx_old');
    });

    it('does not drop an index listed in the table unmanagedIndexes', function (): void {
        $entitySchema = [
            'shows' => new Table(
                'shows',
                [new Column('id', 'INT', primaryKey: true)],
                unmanagedIndexes: ['shows_live_partial_idx'],
            ),
        ];
        $databaseSchema = [
            'shows' => new Table(
                'shows',
                [new Column('id', 'INT', primaryKey: true)],
                [new Index('shows_live_partial_idx', ['id'], where: 'id > 0')],
            ),
        ];

        $diff = $this->calculator->calculate($entitySchema, $databaseSchema);

        expect($diff->isEmpty())->toBeTrue();
    });

    it('does not drop an index matching a configured ignore pattern', function (): void {
        $calculator = new DiffCalculator(['shows_manual_idx', '*_gin_idx']);
        $entitySchema = [
            'shows' => new Table(
                'shows',
                [new Column('id', 'INT', primaryKey: true)],
            ),
        ];
        $databaseSchema = [
            'shows' => new Table(
                'shows',
                [new Column('id', 'INT', primaryKey: true)],
                [
                    new Index('shows_manual_idx', ['id']),
                    new Index('shows_tags_gin_idx', ['id']),
                ],
            ),
        ];

        $diff = $calculator->calculate($entitySchema, $databaseSchema);

        expect($diff->isEmpty())->toBeTrue();
    });

    it('still drops undeclared indexes that are not ignored', function (): void {
        $calculator = new DiffCalculator(['*_gin_idx']);
        $entitySchema = [
            'shows' => new Table(
                'shows',
                [new Column('id', 'INT', primaryKey: true)],
                unmanagedIndexes: ['shows_live_partial_idx'],
            ),
        ];
        $databaseSchema = [
            'shows' => new Table(
                'shows',
                [new Column('id', 'INT', primaryKey: true)],
                [
                    new Index('shows_live_partial_idx', ['id']),
                    new Index('shows_stale_idx', ['id']),
                ],
            ),
        ];

        $diff = $calculator->calculate($entitySchema, $databaseSchema);

        expect($diff->tablesToAlter['shows']->indexesToDrop)->toHaveCount(1)
            ->and($diff->tablesToAlter['shows']->indexesToDrop[0]->name)->toBe('shows_stale_idx');
    });

    it('detects new foreign keys', function (): void {
        $entitySchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                    new Column('user_id', 'INT'),
                ],
                [],
                [
                    new ForeignKey(
                        'fk_posts_user',
                        ['user_id'],
                        'users',
                        ['id'],
                        'CASCADE',
                    ),
                ],
            ),
        ];

        $databaseSchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                    new Column('user_id', 'INT'),
                ],
                [],
                [],
            ),
        ];

        $diff = $this->calculator->calculate($entitySchema, $databaseSchema);

        expect($diff->tablesToAlter)->toHaveCount(1);

        $tableDiff = $diff->tablesToAlter['posts'];
        expect($tableDiff->foreignKeysToAdd)
            ->toHaveCount(1)
            ->and($tableDiff->foreignKeysToAdd[0]->name)->toBe('fk_posts_user');
    });

    it('detects foreign keys that need to be dropped', function (): void {
        $entitySchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                    new Column('user_id', 'INT'),
                ],
                [],
                [],
            ),
        ];

        $databaseSchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                    new Column('user_id', 'INT'),
                ],
                [],
                [
                    new ForeignKey(
                        'fk_legacy',
                        ['user_id'],
                        'users',
                        ['id'],
                    ),
                ],
            ),
        ];

        $diff = $this->calculator->calculate($entitySchema, $databaseSchema);

        expect($diff->tablesToAlter)->toHaveCount(1);

        $tableDiff = $diff->tablesToAlter['posts'];
        expect($tableDiff->foreignKeysToDrop)
            ->toHaveCount(1)
            ->and($tableDiff->foreignKeysToDrop[0]->name)->toBe('fk_legacy');
    });

    it('flags destructive operations (DROP) separately', function (): void {
        $entitySchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                ],
            ),
        ];

        $databaseSchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                    new Column('old_column', 'VARCHAR'),
                ],
                [
                    new Index('idx_old', ['old_column']),
                ],
                [
                    new ForeignKey(
                        'fk_old',
                        ['id'],
                        'other',
                        ['id'],
                    ),
                ],
            ),
            'legacy_table' => new Table(
                'legacy_table',
                [
                    new Column('id', 'INT', primaryKey: true),
                ],
            ),
        ];

        $diff = $this->calculator->calculate($entitySchema, $databaseSchema);

        // Non-entity tables (legacy_table) are not dropped
        expect($diff->hasDestructiveChanges())
            ->toBeTrue()
            ->and($diff->getDestructiveChanges())->not->toContain('DROP TABLE legacy_table')
            ->and($diff->getDestructiveChanges())->toContain('DROP COLUMN posts.old_column')
            ->and($diff->getDestructiveChanges())->toContain('DROP INDEX posts.idx_old')
            ->and($diff->getDestructiveChanges())->toContain('DROP FOREIGN KEY posts.fk_old');
    });

    it('treats entity unique=true and db unique=false as equivalent when unique index exists', function (): void {
        // PostgreSQL unique indexes don't set column constraint flag,
        // so entity.unique=true and db.unique=false should be equivalent
        $entitySchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                    new Column('slug', 'VARCHAR', 255, unique: true),
                ],
                [
                    new Index('idx_posts_slug', ['slug'], IndexType::Unique),
                ],
            ),
        ];

        $databaseSchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                    new Column('slug', 'VARCHAR', 255, unique: false),
                ],
                [
                    new Index('idx_posts_slug', ['slug'], IndexType::Unique),
                ],
            ),
        ];

        $diff = $this->calculator->calculate($entitySchema, $databaseSchema);

        expect($diff->isEmpty())->toBeTrue();
    });

    it('treats entity unique=false with unique index and db unique=true as equivalent', function (): void {
        // Entity has unique=false on column but a separate unique Index object
        // DB reports unique=true as a column constraint
        $entitySchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                    new Column('slug', 'VARCHAR', 255, unique: false),
                ],
                [
                    new Index('idx_posts_slug', ['slug'], IndexType::Unique),
                ],
            ),
        ];

        $databaseSchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                    new Column('slug', 'VARCHAR', 255, unique: true),
                ],
                [
                    new Index('idx_posts_slug', ['slug'], IndexType::Unique),
                ],
            ),
        ];

        $diff = $this->calculator->calculate($entitySchema, $databaseSchema);

        expect($diff->isEmpty())->toBeTrue();
    });

    it('returns empty diff when schema matches database', function (): void {
        $schema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                    new Column('title', 'VARCHAR', 255),
                ],
                [
                    new Index('idx_title', ['title']),
                ],
                [],
            ),
        ];

        $diff = $this->calculator->calculate($schema, $schema);

        expect($diff->isEmpty())
            ->toBeTrue()
            ->and($diff->tablesToCreate)->toBeEmpty()
            ->and($diff->tablesToDrop)->toBeEmpty()
            ->and($diff->tablesToAlter)->toBeEmpty();
    });

    it('provides human-readable diff summary', function (): void {
        $entitySchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                    new Column('title', 'VARCHAR', 255),
                    new Column('slug', 'VARCHAR', 255),
                ],
                [
                    new Index('idx_slug', ['slug'], IndexType::Unique),
                ],
            ),
            'comments' => new Table(
                'comments',
                [
                    new Column('id', 'INT', primaryKey: true),
                ],
            ),
        ];

        $databaseSchema = [
            'posts' => new Table(
                'posts',
                [
                    new Column('id', 'INT', primaryKey: true),
                    new Column('title', 'VARCHAR', 100),
                ],
            ),
            'legacy' => new Table(
                'legacy',
                [
                    new Column('id', 'INT', primaryKey: true),
                ],
            ),
        ];

        $diff = $this->calculator->calculate($entitySchema, $databaseSchema);
        $summary = $diff->getSummary();

        // Non-entity tables (legacy) are not dropped
        expect($summary)
            ->toContain('Create table: comments')
            ->not->toContain('Drop table: legacy')
            ->and($summary)->toContain('Alter table: posts')
            ->toContain('Add column: slug')
            ->toContain('Modify column: title')
            ->toContain('Add index: idx_slug');
    });

    it('adds a unique index when an existing column becomes unique', function (): void {
        $diff = $this->calculator->calculate(
            ['users' => uniqueDiffUsers(new Column('email', 'varchar', unique: true))],
            ['users' => uniqueDiffUsers(new Column('email', 'varchar', 255))],
        );

        expect($diff->tablesToAlter['users']->indexesToAdd)->toEqual([
            new Index('users_email_unique', ['email'], IndexType::Unique),
        ])
            ->and($diff->tablesToAlter['users']->indexesToDrop)->toBeEmpty();
    });

    it('drops the unique index when an existing column stops being unique', function (): void {
        $databaseIndex = new Index('email', ['email'], IndexType::Unique);

        $diff = $this->calculator->calculate(
            ['users' => uniqueDiffUsers(new Column('email', 'varchar'))],
            ['users' => uniqueDiffUsers(
                new Column('email', 'varchar', 255, unique: true),
                [$databaseIndex],
            )],
        );

        expect($diff->tablesToAlter['users']->indexesToDrop)->toBe([$databaseIndex])
            ->and($diff->tablesToAlter['users']->indexesToAdd)->toBeEmpty();
    });

    it('keeps an existing single-column unique index of a unique column whatever its name', function (
        string $indexName,
    ): void {
        $diff = $this->calculator->calculate(
            ['users' => uniqueDiffUsers(new Column('email', 'varchar', unique: true))],
            ['users' => uniqueDiffUsers(
                new Column('email', 'varchar', 255, unique: true),
                [new Index($indexName, ['email'], IndexType::Unique)],
            )],
        );

        expect($diff->isEmpty())->toBeTrue();
    })->with(['mysql inline' => 'email', 'pgsql inline' => 'users_email_key', 'derived' => 'users_email_unique']);

    it('does not report a column as modified when only its unique flag differs', function (): void {
        $diff = $this->calculator->calculate(
            ['users' => uniqueDiffUsers(new Column('email', 'varchar', unique: true))],
            ['users' => uniqueDiffUsers(new Column('email', 'varchar', 255))],
        );

        expect($diff->tablesToAlter['users']->columnsToModify)->toBeEmpty();
    });

    it('does not derive a unique index for a column that is being added', function (): void {
        $diff = $this->calculator->calculate(
            ['users' => uniqueDiffUsers(new Column('email', 'varchar', unique: true))],
            ['users' => uniqueDiffUsers()],
        );

        expect($diff->tablesToAlter['users']->columnsToAdd)->toHaveCount(1)
            ->and($diff->tablesToAlter['users']->indexesToAdd)->toBeEmpty();
    });

    it('does not derive a unique index when the entity declares one on the column', function (): void {
        $declared = new Index('idx_users_email', ['email'], IndexType::Unique);

        $diff = $this->calculator->calculate(
            ['users' => uniqueDiffUsers(
                new Column('email', 'varchar', unique: true),
                [$declared],
            )],
            ['users' => uniqueDiffUsers(new Column('email', 'varchar', 255))],
        );

        expect($diff->tablesToAlter['users']->indexesToAdd)->toBe([$declared]);
    });

    it("does not treat a partial unique index as the column's uniqueness", function (): void {
        $partial = new Index(
            'users_email_live',
            ['email'],
            IndexType::Unique,
            'deleted_at IS NULL',
        );

        $diff = $this->calculator->calculate(
            ['users' => uniqueDiffUsers(new Column('email', 'varchar', unique: true))],
            ['users' => uniqueDiffUsers(new Column('email', 'varchar', 255), [$partial])],
        );

        expect($diff->tablesToAlter['users']->indexesToAdd)->toEqual([
            new Index('users_email_unique', ['email'], IndexType::Unique),
        ])
            ->and($diff->tablesToAlter['users']->indexesToDrop)->toBe([$partial]);
    });

    it('drops a unique index on a foreign key column that is no longer unique', function (): void {
        $unique = new Index('team_id', ['team_id'], IndexType::Unique);

        $diff = $this->calculator->calculate(
            ['users' => uniqueDiffUsers(new Column('team_id', 'integer', references: 'teams.id'))],
            ['users' => uniqueDiffUsers(
                new Column('team_id', 'integer', unique: true),
                [$unique],
            )],
        );

        expect($diff->tablesToAlter['users']->indexesToDrop)->toBe([$unique]);
    });

    it('adds a plain replacement index when it drops the only index of a foreign key column', function (): void {
        $diff = $this->calculator->calculate(
            ['users' => uniqueDiffUsers(new Column('team_id', 'integer', references: 'teams.id'))],
            ['users' => uniqueDiffUsers(
                new Column('team_id', 'integer', unique: true),
                [new Index('team_id', ['team_id'], IndexType::Unique)],
            )],
        );

        expect($diff->tablesToAlter['users']->indexesToAdd)->toEqual([
            new Index('users_team_id_index', ['team_id']),
        ]);
    });

    it(
        'adds no replacement index when another index on the database table already leads with the foreign key column',
        function (): void {
            $diff = $this->calculator->calculate(
                ['users' => uniqueDiffUsers(
                    new Column('team_id', 'integer', references: 'teams.id'),
                    [new Index('idx_team_role', ['team_id', 'id'])],
                )],
                ['users' => uniqueDiffUsers(
                    new Column('team_id', 'integer', unique: true),
                    [
                        new Index('team_id', ['team_id'], IndexType::Unique),
                        new Index('idx_team_role', ['team_id', 'id']),
                    ],
                )],
            );

            expect($diff->tablesToAlter['users']->indexesToAdd)->toBeEmpty()
                ->and($diff->tablesToAlter['users']->indexesToDrop)->toHaveCount(1);
        },
    );

    it('keeps the derived unique index name users_email_unique unchanged', function (): void {
        $diff = $this->calculator->calculate(
            ['users' => uniqueDiffUsers(new Column('email', 'varchar', unique: true))],
            ['users' => uniqueDiffUsers(new Column('email', 'varchar', 255))],
        );

        expect($diff->tablesToAlter['users']->indexesToAdd[0]->name)->toBe('users_email_unique');
    });

    it('shortens a derived unique index name over 63 bytes', function (): void {
        $table = fn (bool $unique): Table => new Table(
            'customer_subscription_events',
            [
                new Column('id', 'integer', primaryKey: true, autoIncrement: true),
                new Column('external_billing_reference_id', 'varchar', 191, unique: $unique),
            ],
        );

        $diff = $this->calculator->calculate(
            ['customer_subscription_events' => $table(true)],
            ['customer_subscription_events' => $table(false)],
        );
        $full = 'customer_subscription_events_external_billing_reference_id_unique';

        expect($diff->tablesToAlter['customer_subscription_events']->indexesToAdd)->toEqual([
            new Index(
                'customer_subscription_events_external_billing_r_' . hash('crc32b', $full) . '_unique',
                ['external_billing_reference_id'],
                IndexType::Unique,
            ),
        ]);
    });

    it('shortens a derived foreign key replacement index name over 63 bytes', function (): void {
        $table = fn (bool $unique): Table => new Table(
            'customer_subscription_events',
            [
                new Column('id', 'integer', primaryKey: true, autoIncrement: true),
                new Column(
                    'billing_account_reference_number',
                    'integer',
                    unique: $unique,
                    references: $unique ? null : 'billing_accounts.id',
                ),
            ],
            $unique ? [new Index(
                'billing_account_reference_number',
                ['billing_account_reference_number'],
                IndexType::Unique,
            )] : [],
        );

        $diff = $this->calculator->calculate(
            ['customer_subscription_events' => $table(false)],
            ['customer_subscription_events' => $table(true)],
        );
        $full = 'customer_subscription_events_billing_account_reference_number_index';
        $name = $diff->tablesToAlter['customer_subscription_events']->indexesToAdd[0]->name;

        expect($name)->toBe('customer_subscription_events_billing_account_ref_' . hash('crc32b', $full) . '_index')
            ->and(strlen($name))->toBeLessThanOrEqual(63);
    });

    it('gives two long unique columns sharing a prefix different derived names', function (): void {
        $table = fn (bool $unique): Table => new Table(
            'customer_subscription_events',
            [
                new Column('id', 'integer', primaryKey: true, autoIncrement: true),
                new Column('external_billing_reference_primary', 'varchar', unique: $unique),
                new Column('external_billing_reference_secondary', 'varchar', unique: $unique),
            ],
        );

        $diff = $this->calculator->calculate(
            ['customer_subscription_events' => $table(true)],
            ['customer_subscription_events' => $table(false)],
        );
        [$first, $second] = $diff->tablesToAlter['customer_subscription_events']->indexesToAdd;

        expect($first->name)->not->toBe($second->name)
            ->and(strlen($first->name))->toBeLessThanOrEqual(63)
            ->and(strlen($second->name))->toBeLessThanOrEqual(63);
    });

    it('keeps a non-unique index on a foreign key column', function (): void {
        $diff = $this->calculator->calculate(
            ['users' => uniqueDiffUsers(new Column('team_id', 'integer', references: 'teams.id'))],
            ['users' => uniqueDiffUsers(
                new Column('team_id', 'integer'),
                [new Index('team_id', ['team_id'])],
            )],
        );

        expect($diff->isEmpty())->toBeTrue();
    });
});

describe('DiffCalculator foreign key indexes', function (): void {
    beforeEach(function (): void {
        $this->orderFk = new ForeignKey(
            'fk_order_items_order_id',
            ['order_id'],
            'orders',
            ['id'],
        );
        $this->compositeFk = new ForeignKey(
            'fk_order_items_order_id_product_id',
            ['order_id', 'product_id'],
            'order_products',
            ['order_id', 'product_id'],
        );
    });

    it('keeps the single column index of a foreign key declared without column references', function (): void {
        $diff = $this->calculator->calculate(
            ['order_items' => foreignKeyDiffTable(['order_id'], foreignKeys: [$this->orderFk])],
            ['order_items' => foreignKeyDiffTable(
                ['order_id'],
                [new Index('fk_order_items_order_id', ['order_id'])],
                [$this->orderFk],
            )],
        );

        expect($diff->isEmpty())->toBeTrue();
    });

    it('keeps the multi column index of a composite foreign key', function (): void {
        $diff = $this->calculator->calculate(
            ['order_items' => foreignKeyDiffTable(['order_id', 'product_id'], foreignKeys: [$this->compositeFk])],
            ['order_items' => foreignKeyDiffTable(
                ['order_id', 'product_id'],
                [new Index('fk_order_items_order_id_product_id', ['order_id', 'product_id'])],
                [$this->compositeFk],
            )],
        );

        expect($diff->isEmpty())->toBeTrue();
    });

    it(
        'drops a multi column index whose columns differ from every foreign key\'s columns',
        function (): void {
            $kept = new Index('fk_order_items_order_id_product_id', ['order_id', 'product_id']);
            $partial = new Index('order_items_order_id', ['order_id']);
            $wider = new Index('order_items_wide', ['order_id', 'product_id', 'id']);

            $diff = $this->calculator->calculate(
                ['order_items' => foreignKeyDiffTable(['order_id', 'product_id'], foreignKeys: [$this->compositeFk])],
                ['order_items' => foreignKeyDiffTable(
                    ['order_id', 'product_id'],
                    [$kept, $partial, $wider],
                    [$this->compositeFk],
                )],
            );

            expect($diff->tablesToAlter['order_items']->indexesToDrop)->toBe([$partial, $wider])
                ->and($diff->tablesToAlter['order_items']->indexesToAdd)->toBeEmpty();
        },
    );

    it(
        'adds a replacement index when dropping the unique index of a foreign key column declared without column references',
        function (): void {
            $diff = $this->calculator->calculate(
                ['order_items' => foreignKeyDiffTable(['order_id'], foreignKeys: [$this->orderFk])],
                ['order_items' => foreignKeyDiffTable(
                    ['order_id'],
                    [new Index('order_id', ['order_id'], IndexType::Unique)],
                    [$this->orderFk],
                )],
            );

            expect($diff->tablesToAlter['order_items']->indexesToAdd)->toEqual([
                new Index('order_items_order_id_index', ['order_id']),
            ]);
        },
    );

    it(
        'adds a composite replacement index when dropping the composite unique index a composite foreign key uses',
        function (): void {
            $diff = $this->calculator->calculate(
                ['order_items' => foreignKeyDiffTable(['order_id', 'product_id'], foreignKeys: [$this->compositeFk])],
                ['order_items' => foreignKeyDiffTable(
                    ['order_id', 'product_id'],
                    [new Index(
                        'order_product',
                        ['order_id', 'product_id'],
                        IndexType::Unique,
                    )],
                    [$this->compositeFk],
                )],
            );

            expect($diff->tablesToAlter['order_items']->indexesToAdd)->toEqual([
                new Index('order_items_order_id_product_id_index', ['order_id', 'product_id']),
            ]);
        },
    );

    it('adds no replacement when another index still leads with the composite foreign key columns', function (): void {
        $covering = new Index('order_items_covering', ['order_id', 'product_id', 'id']);

        $diff = $this->calculator->calculate(
            ['order_items' => foreignKeyDiffTable(
                ['order_id', 'product_id'],
                [$covering],
                [$this->compositeFk],
            )],
            ['order_items' => foreignKeyDiffTable(
                ['order_id', 'product_id'],
                [
                    new Index('order_product', ['order_id', 'product_id'], IndexType::Unique),
                    $covering,
                ],
                [$this->compositeFk],
            )],
        );

        expect($diff->tablesToAlter['order_items']->indexesToAdd)->toBeEmpty();
    });

    it(
        'adds a replacement index when dropping a composite index that was the only one leading with a foreign key\'s column',
        function (): void {
            $userFk = new ForeignKey(
                'fk_user_roles_user_id',
                ['user_id'],
                'users',
                ['id'],
            );

            $diff = $this->calculator->calculate(
                ['user_roles' => foreignKeyDiffTable(
                    ['user_id', 'role_id'],
                    foreignKeys: [$userFk],
                    name: 'user_roles',
                )],
                ['user_roles' => foreignKeyDiffTable(
                    ['user_id', 'role_id'],
                    [new Index(
                        'user_role',
                        ['user_id', 'role_id'],
                        IndexType::Unique,
                    )],
                    [$userFk],
                    'user_roles',
                )],
            );

            expect($diff->tablesToAlter['user_roles']->indexesToAdd)->toEqual([
                new Index('user_roles_user_id_index', ['user_id']),
            ]);
        },
    );

    it('keeps the existing replacement index name for single column foreign keys', function (): void {
        $diff = $this->calculator->calculate(
            ['users' => uniqueDiffUsers(new Column('team_id', 'integer', references: 'teams.id'))],
            ['users' => uniqueDiffUsers(
                new Column('team_id', 'integer', unique: true),
                [new Index('team_id', ['team_id'], IndexType::Unique)],
            )],
        );

        expect($diff->tablesToAlter['users']->indexesToAdd[0]->name)->toBe('users_team_id_index');
    });

    it(
        'drops a non-unique foreign key column index when the entity declares an index on the same columns under another name',
        function (): void {
            $auto = new Index('fk_order_items_order_id', ['order_id']);
            $declared = new Index('order_items_order_id_index', ['order_id']);

            $diff = $this->calculator->calculate(
                ['order_items' => foreignKeyDiffTable(
                    ['order_id'],
                    [$declared],
                    [new ForeignKey(
                        'custom_fk_name',
                        ['order_id'],
                        'orders',
                        ['id'],
                    )],
                )],
                ['order_items' => foreignKeyDiffTable(['order_id'], [$auto, $declared])],
            );

            expect($diff->tablesToAlter['order_items']->indexesToDrop)->toBe([$auto]);
        },
    );

    it(
        'keeps a foreign key column index named after a foreign key constraint even when the entity declares an index on the same columns',
        function (): void {
            $auto = new Index('fk_order_items_order_id', ['order_id']);
            $declared = new Index('order_items_order_id_index', ['order_id']);

            $diff = $this->calculator->calculate(
                ['order_items' => foreignKeyDiffTable(
                    ['order_id'],
                    [$declared],
                    [$this->orderFk],
                )],
                ['order_items' => foreignKeyDiffTable(
                    ['order_id'],
                    [$auto, $declared],
                    [$this->orderFk],
                )],
            );

            expect($diff->isEmpty())->toBeTrue();
        },
    );

    it(
        'keeps a non-unique foreign key column index when the entity declares no index on those columns',
        function (): void {
            $auto = new Index('some_old_name', ['order_id']);

            $diff = $this->calculator->calculate(
                ['order_items' => foreignKeyDiffTable(['order_id'], foreignKeys: [$this->orderFk])],
                ['order_items' => foreignKeyDiffTable(['order_id'], [$auto], [$this->orderFk])],
            );

            expect($diff->isEmpty())->toBeTrue();
        },
    );
});
