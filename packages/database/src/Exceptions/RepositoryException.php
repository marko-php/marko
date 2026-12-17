<?php

declare(strict_types=1);

namespace Marko\Database\Exceptions;

use Marko\Core\Exceptions\MarkoException;

/**
 * Exception thrown for repository-related errors.
 */
class RepositoryException extends MarkoException
{
    /**
     * @param class-string $repositoryClass
     */
    public static function missingEntityClass(
        string $repositoryClass,
    ): self {
        return new self(
            message: "Repository '$repositoryClass' does not define ENTITY_CLASS constant",
            context: "Attempting to instantiate repository '$repositoryClass'",
            suggestion: "Add 'protected const string ENTITY_CLASS = YourEntity::class;' to your repository class",
        );
    }

    /**
     * @param class-string $entityClass
     */
    public static function entityNotFound(
        string $entityClass,
        int|string $id,
    ): EntityNotFoundException {
        return new EntityNotFoundException(
            entityClass: $entityClass,
            id: $id,
            message: "Entity '$entityClass' with ID $id not found",
            context: 'Attempting to retrieve entity by ID',
            suggestion: 'Verify the entity exists before attempting to fetch it',
        );
    }

    /**
     * @param class-string $entityClass
     * @param list<string> $properties
     */
    public static function entityNotFoundBy(
        string $entityClass,
        array $properties,
    ): EntityNotFoundException {
        $names = implode(', ', $properties);

        return new EntityNotFoundException(
            entityClass: $entityClass,
            id: null,
            message: "Entity '$entityClass' with the given $names not found",
            context: 'Attempting to retrieve entity by other properties',
            suggestion: 'Verify the entity exists before attempting to fetch it',
        );
    }

    /**
     * @param class-string $entityClass
     */
    public static function primaryKeyChanged(
        string $entityClass,
        string $property,
    ): self {
        return new self(
            message: "The primary key '$property' of a saved '$entityClass' was changed",
            context: 'Attempting to save or delete an entity whose primary key differs from the one it was loaded with',
            suggestion: "To change a key, run the UPDATE with the query builder. To delete the row, delete the entity with its loaded key, or use the query builder. To insert a copy, save a clone with '$property' set to null (or to the new key when PHP sets the keys) and attach clones of its companions, because a clone has none",
        );
    }

    /**
     * @param class-string $entityClass
     */
    public static function rowMissing(
        string $entityClass,
        int|string $id,
    ): EntityRowMissingException {
        return new EntityRowMissingException(
            entityClass: $entityClass,
            id: $id,
            message: "The row of entity '$entityClass' with key $id does not exist, so the update was lost",
            context: 'Attempting to update an entity whose row is gone',
            suggestion: 'The row was deleted, or the key was set by hand (leave an auto-increment key null to insert)',
        );
    }

    /**
     * @param class-string $repositoryClass
     * @param class-string $expectedClass
     * @param class-string $actualClass
     */
    public static function invalidEntityType(
        string $repositoryClass,
        string $expectedClass,
        string $actualClass,
    ): self {
        return new self(
            message: "Repository '$repositoryClass' expects entity of type '$expectedClass', got '$actualClass'",
            context: 'Attempting to save or delete entity',
            suggestion: 'Ensure you are using the correct repository for the entity type',
        );
    }

    /**
     * @param class-string $entityClass
     */
    public static function unknownProperty(
        string $entityClass,
        string $property,
        string $argument,
    ): self {
        return new self(
            message: "Entity '$entityClass' has no mapped property '$property'",
            context: "Resolving the $argument argument of Repository::upsert()",
            suggestion: 'Name entity properties (e.g. emailAddress), not column names; each must carry a #[Column] attribute',
        );
    }

    /**
     * @param class-string $repositoryClass
     */
    public static function queryBuilderNotConfigured(
        string $repositoryClass,
    ): self {
        return new self(
            message: "Repository '$repositoryClass' does not have a query builder factory configured",
            context: 'Attempting to create a custom query',
            suggestion: 'Pass a QueryBuilderFactoryInterface instance as the fourth constructor argument, or ensure the DI container has a QueryBuilderFactoryInterface binding',
        );
    }

    /**
     * @param class-string $class The repository or entity class that has no RelationshipLoader
     */
    public static function relationshipLoaderNotConfigured(
        string $class,
    ): self {
        return new self(
            message: "No RelationshipLoader is configured for '$class'",
            context: 'Calling with() to eager-load relationships',
            suggestion: 'Pass a RelationshipLoader to the Repository constructor (sixth argument) or the RepositoryQueryBuilder constructor (fifth argument), or let the DI container build the repository',
        );
    }

    /**
     * @param class-string $entityClass
     */
    public static function extenderCannotHaveRepository(
        string $entityClass,
    ): self {
        return new self(
            message: "Extender '$entityClass' has no primary key of its own and cannot have a standalone Repository. Use the parent entity's Repository.",
            context: "Constructing a Repository whose ENTITY_CLASS is '$entityClass'",
            suggestion: "Remove the Repository subclass for '$entityClass' and use the parent entity's Repository instead",
        );
    }

    /**
     * @param class-string $entityClass
     * @param list<string> $properties The properties marked as primary key
     */
    public static function multiplePrimaryKeys(
        string $entityClass,
        array $properties,
    ): self {
        $names = implode(', ', $properties);

        return new self(
            message: "Entity '$entityClass' has more than one primary key column ($names), and a repository needs exactly one",
            context: "Constructing a Repository whose ENTITY_CLASS is '$entityClass'",
            suggestion: 'Give the table its own auto-increment key and a unique index on these columns, or read and write it with the query builder',
        );
    }

    /**
     * @param class-string $entityClass The entity that was expected to declare the relationship
     * @param list<string> $availableRelationships The relationship names the entity does declare
     * @param string $call The call that named it, e.g. "with('comments') on repository 'App\PostRepository'"
     */
    public static function unknownRelationship(
        string $entityClass,
        string $relationshipName,
        array $availableRelationships,
        string $call,
    ): self {
        $available = $availableRelationships === []
            ? 'It declares no relationships.'
            : 'Available relationships: ' . implode(', ', $availableRelationships) . '.';

        return new self(
            message: "Entity '$entityClass' does not have a relationship named '$relationshipName'. $available",
            context: "Calling $call",
            suggestion: 'Check the entity class for #[HasOne], #[HasMany], #[BelongsTo], or #[BelongsToMany] attributes and use the correct property name',
        );
    }

    /**
     * @param class-string $entityClass
     */
    public static function relationshipFiltersNotConfigured(
        string $entityClass,
    ): self {
        return new self(
            message: "The query builder for entity '$entityClass' has no RelationshipExistsCompiler configured",
            context: 'Calling whereHas() or whereDoesntHave()',
            suggestion: 'Build the query with Repository::query() or Repository::matching(), or pass a RelationshipExistsCompiler as the sixth RepositoryQueryBuilder constructor argument',
        );
    }

    /**
     * @param class-string $entityClass The entity whose property was expected
     * @param class-string $declaringClass The entity declaring the relationship
     */
    public static function relationshipKeyNotMapped(
        string $entityClass,
        string $property,
        string $declaringClass,
        string $relationshipName,
    ): self {
        return new self(
            message: "Relationship '$relationshipName' on entity '$declaringClass' refers to property '$property', which entity '$entityClass' does not map to a column",
            context: "Compiling a whereHas()/whereDoesntHave() subquery for relationship '$relationshipName'",
            suggestion: "Add a #[Column] property '$property' to '$entityClass', or fix the key named in the relationship attribute on '$declaringClass'",
        );
    }

    /**
     * @param class-string $repositoryClass
     */
    public static function emptyCriteria(
        string $repositoryClass,
        string $method,
    ): self {
        return new self(
            message: "Repository '$repositoryClass' got empty criteria for $method()",
            context: 'An empty array would match every row',
            suggestion: 'Use findAll() to load every entity, or count() for an existence check. If the criteria come from input, check that input first',
        );
    }

    /**
     * @param class-string $repositoryClass
     */
    public static function nullCriterion(
        string $repositoryClass,
        string $method,
        string $property,
        string $column,
    ): self {
        return new self(
            message: "Criterion '$property' of $method() on repository '$repositoryClass' is null",
            context: "The comparison '$column = NULL' matches no row, and a cast can also turn a value into null",
            suggestion: "Use query()->whereNull('$column') to find rows without a value, or skip the lookup when the value is missing",
        );
    }

    /**
     * @param class-string $entityClass
     */
    public static function primaryKeyNotSet(
        string $entityClass,
        string $property,
    ): self {
        return new self(
            message: "Primary key '$property' of entity '$entityClass' is not set",
            context: "Inserting a new '$entityClass'",
            suggestion: "Set '$property' before saving, or let the database generate it: give the column a default and mark it generated, e.g. #[Column(primaryKey: true, type: 'uuid', default: 'gen_random_uuid()', generated: true)]",
        );
    }

    /**
     * @param class-string $entityClass
     */
    public static function persistedWithoutPrimaryKey(
        string $entityClass,
        string $property,
    ): self {
        return new self(
            message: "Entity '$entityClass' was loaded or saved before, but its primary key '$property' is not set",
            context: "Saving or deleting an existing '$entityClass'",
            suggestion: "Include the key column in select() when the entity will be saved or deleted. To insert a copy, save a clone with '$property' set to null, and attach clones of its companions, because a clone has none",
        );
    }

    /**
     * @param class-string $entityClass
     */
    public static function generatedKeyNotReadable(
        string $entityClass,
        string $property,
        string $driverName,
    ): self {
        return new self(
            message: "Primary key '$property' of entity '$entityClass' is generated by the database, but the '$driverName' connection cannot read a generated key back",
            context: "Inserting a new '$entityClass' on a connection without INSERT ... RETURNING",
            suggestion: "Set '$property' in PHP before saving, for example with a UUID from ramsey/uuid or symfony/uid. Reading generated keys back needs INSERT ... RETURNING, which PostgreSQL and MariaDB 10.5+ support and MySQL and MariaDB before 10.5 do not",
        );
    }

    /**
     * @param class-string $entityClass
     */
    public static function notSavedYet(
        string $entityClass,
    ): self {
        return new self(
            message: "Entity '$entityClass' was never saved, so saveIf() has no row to guard",
            context: 'Saving an entity with saveIf() updates an existing row and never inserts one',
            suggestion: 'Use save() to insert a new entity',
        );
    }

    /**
     * @param class-string $repositoryClass
     */
    public static function emptyExpectation(
        string $repositoryClass,
    ): self {
        return new self(
            message: "saveIf() on repository '$repositoryClass' was given no expected values",
            context: 'Without an expected value the guard would match every state of the row',
            suggestion: 'Use save() when the state of the row does not matter, or name the properties the row must hold',
        );
    }

    /**
     * @param class-string $entityClass
     */
    public static function unknownGuardKey(
        string $entityClass,
        string $key,
    ): self {
        return new self(
            message: "Entity '$entityClass' has no property or column '$key' to expect in saveIf()",
            context: 'A key that matches no column could be read by the database as a plain string, and give a wrong answer',
            suggestion: 'Name a property or column of the entity itself. The columns of an attached companion cannot be guarded',
        );
    }

    /**
     * @param class-string $entityClass
     */
    public static function staleGuardedProperty(
        string $entityClass,
        string $property,
    ): self {
        return new self(
            message: "Property '$property' of entity '$entityClass' is unchanged, but its value differs from the one expected for it in saveIf()",
            context: "Saving a '$entityClass' with saveIf(): the entity is out of date, because the row no longer holds what the entity was loaded with",
            suggestion: "Load the entity again before changing it and calling saveIf(), or expect the value the entity holds for '$property'",
        );
    }

    /**
     * @param class-string $entityClass
     */
    public static function returningRowCountMismatch(
        string $entityClass,
        string $column,
        int $expectedCount,
        int $actualCount,
    ): self {
        return new self(
            message: "INSERT ... RETURNING $column returned $actualCount row(s) for $expectedCount inserted '$entityClass' row(s)",
            context: "Reading the database-generated primary key of '$entityClass' back after an insert",
            suggestion: 'This is an unexpected database response; check for triggers or rules that rewrite inserts into the table',
        );
    }
}
