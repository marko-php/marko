<?php

declare(strict_types=1);

namespace Marko\Database\Exceptions;

use Marko\Core\Exceptions\DetailedExceptionInterface;
use Marko\Core\Exceptions\MarkoException;
use Marko\Core\Exceptions\UnsupportedFeature;
use Marko\Core\Exceptions\UnsupportedFeatureExceptionInterface;
use Marko\Database\Migration\MigrationFailureOutcome;
use Throwable;

/**
 * Exception thrown for migration-related errors.
 */
class MigrationException extends MarkoException
{
    /**
     * The original exception is kept as previous, and its suggestion replaces the generic one when it has one.
     * When an outcome is given, the message says what the failure left in the database, and a migration that
     * was rolled back gets a hint when it failed only because it ran inside a transaction.
     */
    public static function migrationFailed(
        string $migrationName,
        string $error,
        ?Throwable $previous = null,
        ?MigrationFailureOutcome $outcome = null,
    ): self {
        $originalSuggestion = ($previous instanceof DetailedExceptionInterface || $previous instanceof UnsupportedFeatureExceptionInterface)
            ? $previous->getSuggestion()
            : '';

        $hint = $outcome === MigrationFailureOutcome::RolledBack
            ? self::transactionHint($previous)
            : '';

        return new self(
            message: "Migration '$migrationName' failed: $error" . self::outcomeSentence($outcome)
                . ($hint !== '' ? " $hint" : ''),
            context: "While running migration '$migrationName'",
            suggestion: match (true) {
                $hint !== '' => $hint,
                $originalSuggestion !== '' => $originalSuggestion,
                default => 'Fix the migration error and try again. You may need to manually revert partial changes.',
            },
            previous: $previous,
        );
    }

    /**
     * What to do about a failure that only happens because the migration ran inside a transaction, found by
     * the SQLSTATE of the query error in the chain.
     */
    private static function transactionHint(
        ?Throwable $error,
    ): string {
        for ($current = $error; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof QueryException) {
                return match ($current->sqlState()) {
                    '25001' => 'The database refuses this statement inside a transaction. Mark the migration '
                        . '#[WithoutTransaction] to run it outside one.',
                    '25P02' => 'An earlier statement in this migration failed and the migration caught that error '
                        . 'and carried on, which PostgreSQL does not allow inside a transaction. Remove the catch '
                        . '(use IF EXISTS or IF NOT EXISTS instead) or mark the migration #[WithoutTransaction].',
                    default => '',
                };
            }
        }

        return '';
    }

    private static function outcomeSentence(
        ?MigrationFailureOutcome $outcome,
    ): string {
        return match ($outcome) {
            MigrationFailureOutcome::RolledBack => '. The migration was rolled back: nothing from it was applied and '
                . 'it was not recorded. Fix it and run the migrations again.',
            MigrationFailureOutcome::MayBePartlyApplied => '. The migration ran without a transaction, so statements '
                . 'before the failing one stay applied. It was not recorded. Check the database and repair it before '
                . 'running the migrations again.',
            MigrationFailureOutcome::Unknown => '. The connection was lost while committing, so whether the migration '
                . 'was applied is unknown. Check the schema and the migrations table before running the migrations '
                . 'again.',
            null => '',
        };
    }

    public static function partialIndexNotSupported(
        string $indexName,
        string $driver,
    ): UnsupportedMigrationFeatureException {
        return new UnsupportedMigrationFeatureException(new UnsupportedFeature(
            feature: 'partial indexes',
            driver: $driver,
            suggestion: "Remove 'where' from the #[Index] attribute, or create the index by hand in a migration and "
                . 'list its name in #[Table(unmanagedIndexes: [...])] so db:migrate leaves it alone.',
            context: "While generating SQL for index '$indexName'",
            message: "Index '$indexName' declares a WHERE predicate, but $driver does not support partial indexes",
        ));
    }

    public static function missingPreviousColumn(
        string $table,
        string $column,
    ): self {
        return new self(
            message: "Column '$table.$column' is modified, but the diff holds no previous definition for it",
            context: "While generating SQL to modify column '$table.$column'",
            suggestion: 'Build the TableDiff with columnsToModifyFrom holding the database\'s current definition of '
                . 'every column in columnsToModify (DiffCalculator does this for you).',
        );
    }

    public static function controlCharacterInIdentifier(
        string $identifier,
    ): self {
        $visible = addcslashes($identifier, "\0..\37\177\\");

        return new self(
            message: "Identifier '$visible' contains a control character",
            context: 'While generating a migration from the schema diff',
            suggestion: 'Rename the table, column, index or constraint in the database so its name holds no control '
                . 'characters (newlines, tabs, NUL), then run the migration generator again.',
        );
    }

    public static function pathCharacterInTableName(
        string $name,
    ): self {
        $visible = addcslashes($name, "\0..\37\177\\");

        return new self(
            message: "Table name '$visible' contains a path separator and cannot be used in a migration file name",
            context: 'While generating a migration file name from the schema diff',
            suggestion: 'Rename the table in the database so its name holds no "/" or "\\" characters, then run '
                . 'the migration generator again.',
        );
    }

    public static function parentSegmentInTableName(
        string $name,
    ): self {
        $visible = addcslashes($name, "\0..\37\177\\");

        return new self(
            message: "Table name '$visible' contains a parent directory segment ('..') and cannot be used in a "
                . 'migration file name',
            context: 'While generating a migration file name from the schema diff',
            suggestion: 'Rename the table in the database so its name does not contain "..", then run the migration '
                . 'generator again.',
        );
    }

    public static function emptyDefaultExpression(): self
    {
        return new self(
            message: 'A default expression cannot be empty',
            context: 'While creating a column default Expression',
            suggestion: "Pass the SQL of the default, such as new Expression('gen_random_uuid()'), or remove the "
                . 'default.',
        );
    }

    public static function nothingToModify(
        string $table,
        string $column,
        string $driver,
    ): self {
        return new self(
            message: "Column '$table.$column' has no type, nullability or default change for $driver to apply",
            context: "While generating SQL to modify column '$table.$column'",
            suggestion: 'Only call generateModifyColumn() when the type, nullability or default differs. A uniqueness '
                . 'change is applied through the index diff.',
        );
    }

    /**
     * @param list<string> $changes The changes the diff reported, such as `Modify column: title`
     */
    public static function emptyAlterMigration(
        string $table,
        array $changes,
    ): self {
        $changeList = implode('; ', $changes);

        return new self(
            message: "The schema diff reports changes to table '$table' ($changeList), but the SQL generator "
                . 'produced no statements for them',
            context: "While generating the alter migration for table '$table'",
            suggestion: 'The diff and the SQL generator disagree about this table, so no migration was written. Compare '
                . "the entity definition with the database's table definition and report the mismatch; until it is "
                . 'fixed, write any real change to this table by hand in a migration.',
        );
    }

    public static function rebuildNeedsCurrentTable(
        string $table,
        string $driver,
    ): self {
        return new self(
            message: "Cannot rebuild table '$table' on $driver: the table diff does not carry the current table",
            context: "While generating SQL to rebuild table '$table'",
            suggestion: 'Build the diff with DiffCalculator, which records the database\'s current table on every '
                . 'table diff.',
        );
    }

    public static function columnChangeNotSupported(
        string $table,
        string $column,
        string $driver,
        string $change,
    ): UnsupportedMigrationFeatureException {
        return new UnsupportedMigrationFeatureException(new UnsupportedFeature(
            feature: 'in-place column changes',
            driver: $driver,
            suggestion: 'Write this change by hand in a migration (for example, add a new column, copy the data and '
                . 'drop the old one), then run db:migrate again.',
            context: "While generating SQL to modify column '$table.$column'",
            message: "Cannot change the $change of column '$table.$column' in place on $driver",
        ));
    }

    /**
     * @param list<string> $existingColumns The columns of the table's current primary key
     * @param list<string> $newColumns The added columns the entity declares as primary key
     */
    public static function primaryKeyAlreadyExists(
        string $table,
        array $existingColumns,
        array $newColumns,
    ): self {
        $quote = static fn (array $columns): string => "'" . implode("', '", $columns) . "'";
        $noun = count($newColumns) === 1 ? 'column' : 'columns';

        return new self(
            message: "Cannot add primary key $noun {$quote($newColumns)} to table '$table', which already has a primary "
                . "key on {$quote($existingColumns)}",
            context: "While generating SQL to add columns to table '$table'",
            suggestion: 'A table has one primary key, and the diff does not replace it. Write this change by hand in a '
                . 'migration (drop the current primary key, add the new columns and their key), then run db:migrate '
                . 'again.',
        );
    }

    /**
     * @param array<string> $searchedLocations Every place the file was looked for; empty when only database/migrations/ was
     */
    public static function migrationNotFound(
        string $migrationName,
        array $searchedLocations = [],
    ): self {
        if ($searchedLocations === []) {
            return new self(
                message: "Migration file for '$migrationName' not found",
                context: "While looking for migration '$migrationName'",
                suggestion: 'Ensure the migration file exists in the database/migrations/ directory.',
            );
        }

        return new self(
            message: "Migration file for '$migrationName' not found. Searched: " . implode(', ', $searchedLocations),
            context: "While looking for migration '$migrationName'",
            suggestion: 'Restore the migration file, or reinstall the module that shipped it.',
        );
    }

    public static function invalidMigrationName(
        string $migrationName,
    ): self {
        return new self(
            message: "Invalid migration name '$migrationName': names must not contain '/', '\\', '..' or NUL bytes",
            context: 'While resolving a migration name read from the migrations table',
            suggestion: 'Migration names are plain file names in database/migrations/. Remove or correct the row in '
                . 'the migrations table; a name like this suggests the table was tampered with.',
        );
    }

    public static function invalidMigration(
        string $migrationName,
    ): self {
        return new self(
            message: "Migration '$migrationName' is invalid",
            context: "While loading migration '$migrationName'",
            suggestion: 'Migration files must return an instance of Migration class.',
        );
    }

    public static function duplicateDataMigration(
        string $migrationName,
        string $firstPath,
        string $secondPath,
    ): self {
        return new self(
            message: "Data migration '$migrationName' exists twice in one module: $firstPath and $secondPath",
            context: 'While discovering data migrations in the Data and src/Data folders of one module',
            suggestion: 'Only one of them could be recorded under this name. Rename or remove one of the files, and '
                . 'keep the one that is already recorded under its name.',
        );
    }

    /**
     * @param array<string> $paths Every file that holds a data migration with this name
     */
    public static function ambiguousDataMigration(
        string $migrationName,
        array $paths,
    ): self {
        return new self(
            message: "Data migration '$migrationName' exists in more than one module: " . implode(', ', $paths),
            context: "While resolving the recorded data migration '$migrationName'",
            suggestion: 'It is unknown which of them ran, so none is rolled back. Rename or remove the files you '
                . 'did not run, and keep the one that is recorded under this name.',
        );
    }

    /**
     * @param array<string> $names The recorded data migrations
     */
    public static function dataMigrationsWithoutDataMigrator(
        array $names,
    ): self {
        $list = implode(', ', $names);

        return new self(
            message: "Cannot rebuild: the data migrations $list are recorded, but the command was built without a "
                . 'DataMigrator, so it could not run them again after the reset',
            context: 'While preparing db:rebuild',
            suggestion: 'Let the container build the command so it receives a DataMigrator, or pass one as the '
                . 'third constructor argument',
        );
    }

    public static function unsupportedIndexType(
        string $indexName,
        string $type,
        string $driver,
    ): UnsupportedMigrationFeatureException {
        return new UnsupportedMigrationFeatureException(new UnsupportedFeature(
            feature: 'this index type',
            driver: $driver,
            suggestion: "Remove the $type index from the entity, or create it by hand in a migration and list its "
                . 'name in #[Table(unmanagedIndexes: [...])] so db:migrate leaves it alone.',
            context: "While generating SQL for index '$indexName'",
            message: "Index '$indexName' is a $type index, which $driver does not support",
        ));
    }

    public static function foreignKeyChangeRequiresRebuild(
        string $table,
        string $foreignKey,
        string $driver,
    ): UnsupportedMigrationFeatureException {
        return new UnsupportedMigrationFeatureException(new UnsupportedFeature(
            feature: 'in-place foreign key changes',
            driver: $driver,
            suggestion: 'This change runs as a table rebuild through generateUp(); do not call the single-statement '
                . 'foreign key methods for it.',
            context: "While generating SQL for foreign key '$foreignKey' on '$table'",
            message: "$driver cannot add or drop foreign key '$foreignKey' on existing table '$table' in place; "
                . 'the change needs a table rebuild',
        ));
    }

    public static function unsupportedDefaultType(
        string $table,
        string $column,
        mixed $default,
    ): self {
        $type = get_debug_type($default);

        return new self(
            message: "Column '$table.$column' has a default of type $type, which cannot be written as SQL",
            context: "While generating the default for column '$table.$column'",
            suggestion: 'Use a string, number or boolean, or an Expression for a database expression, in '
                . "#[Column(default: ...)]. The attribute wins over the property's initial value.",
        );
    }

    public static function unsupportedDefaultExpression(
        string $table,
        string $column,
        string $expression,
        string $driver,
    ): UnsupportedMigrationFeatureException {
        return new UnsupportedMigrationFeatureException(new UnsupportedFeature(
            feature: 'this default expression',
            driver: $driver,
            suggestion: "Use CURRENT_TIMESTAMP, CURRENT_DATE or CURRENT_TIME, or a parenthesised expression $driver "
                . 'understands.',
            context: "While generating the default for column '$table.$column'",
            message: "Column '$table.$column' has the default expression '$expression', which $driver does not support",
        ));
    }

    public static function nonUtcCurrentTimeDefault(
        string $table,
        string $column,
        string $expression,
        string $timezone,
        string $driver,
    ): UnsupportedMigrationFeatureException {
        return new UnsupportedMigrationFeatureException(new UnsupportedFeature(
            feature: 'non-UTC current-time defaults',
            driver: $driver,
            suggestion: 'Set database.timezone to UTC, or set the value from application code instead of a column '
                . 'default.',
            context: "While generating the default for column '$table.$column'",
            message: "Column '$table.$column' defaults to $expression, which $driver always evaluates in UTC, "
                . "but database.timezone is '$timezone'",
        ));
    }
}
