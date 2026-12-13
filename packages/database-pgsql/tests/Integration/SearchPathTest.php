<?php

declare(strict_types=1);

namespace Marko\Database\PgSql\Tests\Integration;

use DateTimeImmutable;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Index;
use Marko\Database\Attributes\Table;
use Marko\Database\Diff\DiffCalculator;
use Marko\Database\Diff\ExpressionDefaultCanonicalizer;
use Marko\Database\Diff\SchemaDiff;
use Marko\Database\Entity\Entity;
use Marko\Database\Entity\EntityMetadataFactory;
use Marko\Database\Entity\SchemaBuilder;
use Marko\Database\PgSql\Connection\PgSqlConnection;
use Marko\Database\PgSql\Introspection\PgSqlIntrospector;
use Marko\Database\PgSql\Sql\PgSqlGenerator;
use Marko\Database\PgSql\Sql\PgSqlIdentifier;
use Marko\Database\PgSql\Tests\Fixtures\IntegrationDatabase;
use Marko\Database\Schema\Expression;
use Marko\Database\Schema\Table as SchemaTable;

/*
 * The introspector resolves a table name along the connection's search_path, as PostgreSQL does for an unqualified
 * name, against a real PostgreSQL server. The tests switch the path with SET search_path on their own connection,
 * and create and drop the search_path_* schemas and tables. They never change a role or database setting.
 *
 * Settings come from tests/Fixtures/IntegrationDatabase. With MARKO_INTEGRATION_REQUIRED set (CI), a missing host
 * fails instead of skipping. Part of the integration-services group.
 */

/**
 * The schema table an entity declares.
 */
function searchPathSchema(
    object $entity,
): SchemaTable {
    return new SchemaBuilder()->build(new EntityMetadataFactory()->parse($entity::class));
}

pest()->group('integration-services');

beforeEach(function (): void {
    $config = IntegrationDatabase::config();

    if ($config === null) {
        $this->markTestSkipped(IntegrationDatabase::SKIP_REASON);
    }

    $this->connection = new PgSqlConnection($config);
    $this->first = 'search_path_first';
    $this->later = 'search_path_later';
    $this->mixed = 'Search_Path_Mixed';
    $this->missing = 'search_path_missing';

    $this->cleanUp = function (): void {
        $this->connection->execute('SET search_path TO public');

        foreach ([$this->first, $this->later, $this->mixed, $this->missing] as $schema) {
            $this->connection->execute('DROP SCHEMA IF EXISTS ' . PgSqlIdentifier::quote($schema) . ' CASCADE');
        }

        $tables = [
            'search_path_members',
            'search_path_teams',
            'search_path_dup',
            'search_path_in_first',
            'search_path_in_later',
            'search_path_in_public',
        ];

        foreach ($tables as $table) {
            $this->connection->execute("DROP TABLE IF EXISTS public.$table CASCADE");
        }
    };
    ($this->cleanUp)();

    $this->createSchema = function (string $schema): void {
        $this->connection->execute('CREATE SCHEMA ' . PgSqlIdentifier::quote($schema));
    };

    $this->usePath = function (string ...$schemas): void {
        $this->connection->execute(
            'SET search_path TO ' . implode(', ', array_map(PgSqlIdentifier::quote(?), $schemas)),
        );
    };

    $this->generator = new PgSqlGenerator();
    $this->introspector = new PgSqlIntrospector($this->connection);

    // The tables this file created and the path shows, so tables other tests leave in public do not count
    $this->visibleTables = fn (?PgSqlIntrospector $introspector = null): array => array_values(array_filter(
        ($introspector ?? $this->introspector)->getTables(),
        fn (string $table): bool => str_starts_with($table, 'search_path_'),
    ));

    // As db:diff does: expression defaults PostgreSQL respells are settled before the diff
    $this->diffAgainst = function (SchemaTable ...$entityTables): SchemaDiff {
        $entitySchema = [];
        $databaseSchema = [];

        foreach ($entityTables as $entityTable) {
            $entitySchema[$entityTable->name] = $entityTable;
            $databaseTable = $this->introspector->getTable($entityTable->name);

            if ($databaseTable !== null) {
                $databaseSchema[$entityTable->name] = $databaseTable;
            }
        }

        return new DiffCalculator()->calculate(
            new ExpressionDefaultCanonicalizer($this->introspector)->canonicalize($entitySchema, $databaseSchema),
            $databaseSchema,
        );
    };

    $this->run = function (array $statements): void {
        foreach ($statements as $statement) {
            $this->connection->execute($statement);
        }
    };

    $this->migrate = function (SchemaTable ...$entityTables): void {
        ($this->run)($this->generator->generateUp(($this->diffAgainst)(...$entityTables)));
    };

    $this->teams = searchPathSchema(new #[Table('search_path_teams')] class () extends Entity
    {
        /** @noinspection PhpUnused - Entity property for structural definition */
        #[Column(primaryKey: true, autoIncrement: true)]
        public int $id;

        /** @noinspection PhpUnused - Entity property for structural definition */
        #[Column(length: 100, unique: true)]
        public string $name;
    });

    $this->members = searchPathSchema(
        new #[Table('search_path_members')]
        #[Index(['email'])]
        #[Index(['email'], where: 'deleted_at IS NULL', name: 'search_path_members_live_email')]
        class () extends Entity
        {
            /** @noinspection PhpUnused - Entity property for structural definition */
            #[Column(primaryKey: true, autoIncrement: true)]
            public int $id;

            /** @noinspection PhpUnused - Entity property for structural definition */
            #[Column(references: 'search_path_teams.id')]
            public int $teamId;

            /** @noinspection PhpUnused - Entity property for structural definition */
            #[Column(length: 191)]
            public string $email;

            /** @noinspection PhpUnused - Entity property for structural definition */
            #[Column]
            public ?DateTimeImmutable $deletedAt = null;

            /** @noinspection PhpUnused - Entity property for structural definition */
            #[Column(default: new Expression("now() + interval '1 day'"))]
            public DateTimeImmutable $expiresAt;
        },
    );
});

afterEach(function (): void {
    if (isset($this->connection)) {
        ($this->cleanUp)();
        $this->connection->disconnect();
    }
});

describe('PostgreSQL introspection along the search_path', function (): void {
    it('finds a table in a search_path schema other than public', function (): void {
        ($this->createSchema)($this->first);
        ($this->usePath)($this->first, 'public');
        ($this->migrate)($this->teams, $this->members);

        expect($this->introspector->tableExists('search_path_teams'))->toBeTrue()
            ->and(($this->visibleTables)())->toBe(['search_path_members', 'search_path_teams'])
            ->and(array_column($this->introspector->getColumns('search_path_teams'), 'name'))->toBe(['id', 'name'])
            ->and($this->introspector->getPrimaryKey('search_path_teams'))->toBe(['id']);
    });

    it('diffs empty after creating tables in a schema other than public', function (): void {
        ($this->createSchema)($this->mixed);
        ($this->usePath)($this->mixed, 'public');
        ($this->migrate)($this->teams, $this->members);
        $members = $this->introspector->getTable('search_path_members');

        expect(($this->diffAgainst)($this->teams, $this->members)->isEmpty())->toBeTrue()
            ->and(array_column($members->indexes, 'name'))->toContain('search_path_members_live_email')
            ->and($members->foreignKeys)->toHaveCount(1)
            ->and($members->foreignKeys[0]->referencedTable)->toBe('search_path_teams');
    });

    it('lists a table once and reads it from the first schema that holds it', function (): void {
        ($this->createSchema)($this->first);
        ($this->createSchema)($this->later);
        $this->connection->execute('CREATE TABLE "search_path_first".search_path_dup (first_column INTEGER)');
        $this->connection->execute('CREATE TABLE "search_path_later".search_path_dup (later_column INTEGER)');
        ($this->usePath)($this->first, $this->later);

        expect(($this->visibleTables)())->toBe(['search_path_dup'])
            ->and(array_column($this->introspector->getColumns('search_path_dup'), 'name'))->toBe(['first_column']);
    });

    it('finds a table that only a later schema on the search_path holds', function (): void {
        ($this->createSchema)($this->first);
        ($this->createSchema)($this->later);
        $this->connection->execute('CREATE TABLE "search_path_later".search_path_dup (later_column INTEGER)');
        ($this->usePath)($this->first, $this->later);

        expect($this->introspector->tableExists('search_path_dup'))->toBeTrue()
            ->and(($this->visibleTables)())->toBe(['search_path_dup'])
            ->and(array_column($this->introspector->getColumns('search_path_dup'), 'name'))->toBe(['later_column']);
    });

    it('applies a generated column change to the table it read from a later schema', function (): void {
        ($this->createSchema)($this->first);
        ($this->createSchema)($this->later);
        ($this->usePath)($this->later);
        ($this->migrate)($this->teams);
        ($this->usePath)($this->first, $this->later);

        $widerTeams = searchPathSchema(new #[Table('search_path_teams')] class () extends Entity
        {
            /** @noinspection PhpUnused - Entity property for structural definition */
            #[Column(primaryKey: true, autoIncrement: true)]
            public int $id;

            /** @noinspection PhpUnused - Entity property for structural definition */
            #[Column(length: 100, unique: true)]
            public string $name;

            /** @noinspection PhpUnused - Entity property for structural definition */
            #[Column(length: 50)]
            public string $note = '';
        });
        $diff = ($this->diffAgainst)($widerTeams);
        ($this->run)($this->generator->generateUp($diff));

        $tablesIn = fn (string $schema): array => array_column($this->connection->query(
            "SELECT table_name FROM information_schema.tables WHERE table_schema = '$schema'",
        ), 'table_name');
        $columnsIn = fn (string $schema): array => array_column($this->connection->query(
            "SELECT column_name FROM information_schema.columns WHERE table_schema = '$schema' "
            . "AND table_name = 'search_path_teams' ORDER BY ordinal_position",
        ), 'column_name');

        expect($diff->isEmpty())->toBeFalse()
            ->and($columnsIn($this->later))->toBe(['id', 'name', 'note'])
            ->and($tablesIn($this->first))->toBeEmpty()
            ->and(($this->diffAgainst)($widerTeams)->isEmpty())->toBeTrue();
    });

    it('skips a search_path schema that does not exist', function (): void {
        ($this->createSchema)($this->first);
        ($this->usePath)($this->missing, $this->first, 'public');
        ($this->migrate)($this->teams, $this->members);

        expect($this->introspector->tableExists('search_path_members'))->toBeTrue()
            ->and(($this->visibleTables)())->toBe(['search_path_members', 'search_path_teams'])
            ->and(($this->diffAgainst)($this->teams, $this->members)->isEmpty())->toBeTrue();
    });

    it('finds no tables when no schema on the search_path exists', function (): void {
        $this->connection->execute('CREATE TABLE public.search_path_teams (id INTEGER PRIMARY KEY, name TEXT UNIQUE)');
        ($this->usePath)($this->missing);

        expect(($this->visibleTables)())->toBeEmpty()
            ->and($this->introspector->tableExists('search_path_teams'))->toBeFalse()
            ->and($this->introspector->getTable('search_path_teams'))->toBeNull()
            ->and($this->introspector->getColumns('search_path_teams'))->toBeEmpty()
            ->and($this->introspector->getIndexes('search_path_teams'))->toBeEmpty()
            ->and($this->introspector->getForeignKeys('search_path_teams'))->toBeEmpty()
            ->and($this->introspector->getPrimaryKey('search_path_teams'))->toBeEmpty();
    });

    it('does not see tables of a schema outside the search_path', function (): void {
        ($this->createSchema)($this->first);
        ($this->createSchema)($this->mixed);
        $this->connection->execute('CREATE TABLE public.search_path_in_public (id INTEGER)');
        $this->connection->execute('CREATE TABLE "Search_Path_Mixed".search_path_dup (id INTEGER)');
        ($this->usePath)($this->first);

        expect(($this->visibleTables)())->toBeEmpty()
            ->and($this->introspector->tableExists('search_path_in_public'))->toBeFalse()
            ->and($this->introspector->tableExists('search_path_dup'))->toBeFalse();
    });

    it('follows a search_path that changes on the open connection', function (): void {
        ($this->createSchema)($this->first);
        ($this->createSchema)($this->later);
        $this->connection->execute('CREATE TABLE "search_path_first".search_path_in_first (id INTEGER)');
        $this->connection->execute('CREATE TABLE "search_path_later".search_path_in_later (id INTEGER)');

        ($this->usePath)($this->first);
        $beforeSwitch = ($this->visibleTables)();
        ($this->usePath)($this->later);

        expect($beforeSwitch)->toBe(['search_path_in_first'])
            ->and(($this->visibleTables)())->toBe(['search_path_in_later'])
            ->and($this->introspector->tableExists('search_path_in_first'))->toBeFalse()
            ->and($this->introspector->tableExists('search_path_in_later'))->toBeTrue();
    });

    it('reads only the schema passed to the constructor', function (): void {
        ($this->createSchema)($this->first);
        ($this->createSchema)($this->later);
        $this->connection->execute('CREATE TABLE "search_path_first".search_path_in_first (id INTEGER)');
        $this->connection->execute('CREATE TABLE "search_path_later".search_path_in_later (id INTEGER)');
        $this->connection->execute('CREATE TABLE public.search_path_in_public (id INTEGER)');
        ($this->usePath)($this->first, $this->later, 'public');
        $pinned = new PgSqlIntrospector($this->connection, $this->later);

        expect(($this->visibleTables)($pinned))->toBe(['search_path_in_later'])
            ->and($pinned->tableExists('search_path_in_later'))->toBeTrue()
            ->and($pinned->tableExists('search_path_in_first'))->toBeFalse()
            ->and($pinned->tableExists('search_path_in_public'))->toBeFalse();
    });

    it('reads the public schema on the default search_path', function (): void {
        $this->connection->execute('CREATE TABLE public.search_path_in_public (id INTEGER)');
        $this->connection->execute('RESET search_path');

        expect(($this->visibleTables)())->toBe(['search_path_in_public'])
            ->and($this->introspector->tableExists('search_path_in_public'))->toBeTrue()
            ->and(array_column($this->introspector->getColumns('search_path_in_public'), 'name'))->toBe(['id']);
    });
});
