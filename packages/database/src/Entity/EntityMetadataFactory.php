<?php

declare(strict_types=1);

namespace Marko\Database\Entity;

use BackedEnum;
use DateTimeImmutable;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Exceptions\HiddenPropertyException;
use Marko\Core\Support\HiddenProperties;
use Marko\Database\Attributes\BelongsTo;
use Marko\Database\Attributes\BelongsToMany;
use Marko\Database\Attributes\Cast;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Encrypted;
use Marko\Database\Attributes\ForeignKey;
use Marko\Database\Attributes\HasMany;
use Marko\Database\Attributes\HasOne;
use Marko\Database\Attributes\Index;
use Marko\Database\Attributes\Table;
use Marko\Database\Attributes\Timestamps;
use Marko\Database\Entity\Cast\CastInterface;
use Marko\Database\Exceptions\EntityException;
use Marko\Database\Exceptions\MissingPrimaryKeyException;
use Marko\Encryption\Contracts\EncryptorInterface;
use ReflectionClass;
use ReflectionEnum;
use ReflectionException;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionUnionType;

/**
 * Parses entity classes and extracts metadata from attributes.
 */
class EntityMetadataFactory
{
    /**
     * PHP type to database type mapping.
     */
    private const array TYPE_MAP = [
        'int' => 'integer',
        'string' => 'varchar',
        'float' => 'decimal',
        'bool' => 'boolean',
        'array' => 'json',
    ];

    /**
     * @var array<class-string, EntityMetadata<Entity>>
     */
    private array $cache = [];

    public function __construct(
        private readonly ?ContainerInterface $container = null,
    ) {}

    /**
     * Parse an entity class and return its metadata.
     *
     * @template T of Entity = Entity
     * @param class-string<T> $entityClass
     * @return EntityMetadata<T>
     * @throws EntityException|HiddenPropertyException|MissingPrimaryKeyException
     */
    public function parse(
        string $entityClass,
    ): EntityMetadata {
        if (isset($this->cache[$entityClass])) {
            return $this->cache[$entityClass];
        }

        $reflection = new ReflectionClass($entityClass);

        $this->validateEntity($reflection, $entityClass);
        HiddenProperties::of($entityClass);

        $tableAttr = $reflection->getAttributes(Table::class)[0]->newInstance();
        $isExtender = $tableAttr->extends !== null;

        $tableName = $this->extractTableName($reflection);
        $columns = [];
        $indexes = [];
        $properties = [];
        $relationships = [];
        $primaryKey = null;

        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            $relationship = $this->extractRelationship($property, $entityClass);
            if ($relationship !== null) {
                $relationships[$property->getName()] = $relationship;
                continue;
            }

            $columnAttributes = $property->getAttributes(Column::class);

            if (count($columnAttributes) === 0) {
                continue;
            }

            $columnAttr = $columnAttributes[0]->newInstance();
            $propertyName = $property->getName();

            if (
                $isExtender
                && $columnAttr->autoIncrement
            ) {
                throw EntityException::extenderDeclaresAutoIncrement(
                    entityClass: $entityClass,
                    property: $propertyName,
                );
            }

            if (
                $isExtender
                && $columnAttr->primaryKey
            ) {
                throw EntityException::extenderDeclaresPrimaryKey(entityClass: $entityClass, property: $propertyName);
            }

            $columnName = $columnAttr->name ?? $this->camelToSnakeCase($propertyName);
            $type = $property->getType();

            if ($type instanceof ReflectionNamedType) {
                $phpType = $type->getName();
                $dbType = $columnAttr->type;
                $nullable = $type->allowsNull();
            } elseif ($type instanceof ReflectionUnionType) {
                // A union type (e.g. a polymorphic foreign key declared as `int|string`)
                // has no single reflection type to infer a database column type from, so
                // an explicit #[Column(type: ...)] is required to resolve the ambiguity.
                if ($columnAttr->type === null) {
                    throw EntityException::unionTypeRequiresColumnType(
                        entityClass: $entityClass,
                        property: $propertyName,
                    );
                }

                $phpType = (string) $type;
                $dbType = $columnAttr->type;
                $nullable = $type->allowsNull();
            } else {
                throw EntityException::missingTypeDeclaration(entityClass: $entityClass, property: $propertyName);
            }
            $default = $property->hasDefaultValue() ? $property->getDefaultValue() : null;

            // Convert BackedEnum default values to their backing value for database storage
            if ($default instanceof BackedEnum) {
                $default = $default->value;
            }

            $castClass = null;
            $castAttributes = $property->getAttributes(Cast::class);

            if ($castAttributes !== []) {
                $castClass = $castAttributes[0]->newInstance()->castClass;

                if (!is_a($castClass, CastInterface::class, true)) {
                    throw EntityException::castClassInvalid(
                        castClass: $castClass,
                        context: "$entityClass::\$$propertyName",
                    );
                }
            }

            $encrypted = $property->getAttributes(Encrypted::class) !== [];

            if ($encrypted) {
                $this->validateEncryptedProperty($entityClass, $propertyName, $columnAttr, $castClass !== null);
                $dbType = 'text';
            }

            $dbType ??= $this->inferDatabaseType($entityClass, $propertyName, $phpType, $castClass !== null);

            if (
                $castClass === null
                && $columnAttr->type === 'json'
                && $phpType !== 'array'
            ) {
                throw EntityException::jsonColumnTypeMismatch(
                    entityClass: $entityClass,
                    property: $propertyName,
                    actualType: $phpType,
                );
            }

            if (
                $columnAttr->nullable !== null
                && $columnAttr->nullable !== $nullable
            ) {
                throw EntityException::columnNullableMismatch(
                    entityClass: $entityClass,
                    property: $propertyName,
                    nullableFlag: $columnAttr->nullable,
                    phpType: (string) $type,
                );
            }

            if (
                $columnAttr->autoIncrement
                && !$columnAttr->primaryKey
            ) {
                throw EntityException::autoIncrementWithoutPrimaryKey(
                    entityClass: $entityClass,
                    property: $propertyName,
                );
            }

            if ($columnAttr->generated) {
                $this->validateGeneratedColumn($entityClass, $propertyName, $columnAttr);
            }

            if ($columnAttr->primaryKey) {
                $primaryKey = $propertyName;
            }

            if (is_array($columnAttr->default)) {
                throw EntityException::arrayColumnDefault(entityClass: $entityClass, property: $propertyName);
            }

            // An array initial value is PHP's starting value for new entities, never a SQL default
            $columns[] = new ColumnMetadata(
                $columnName,
                $dbType,
                $columnAttr->length,
                $nullable,
                $columnAttr->default ?? (is_array($default) ? null : $default),
                $columnAttr->unique,
                $columnAttr->primaryKey,
                $columnAttr->autoIncrement,
                $columnAttr->references,
                $columnAttr->onDelete,
                $columnAttr->onUpdate,
            );

            // Detect if the type is a BackedEnum
            $enumClass = null;
            if (
                enum_exists($phpType)
                && is_subclass_of($phpType, BackedEnum::class)
            ) {
                $enumClass = $phpType;
            }

            $properties[$propertyName] = new PropertyMetadata(
                $propertyName,
                $columnName,
                $phpType,
                $nullable,
                $columnAttr->primaryKey,
                $columnAttr->autoIncrement,
                $enumClass,
                $columnAttr->default ?? $default,
                $columnAttr->type,
                $castClass,
                $encrypted,
                $columnAttr->generated,
                $tableName,
            );
        }

        if (count($columns) === 0) {
            throw EntityException::noColumns($entityClass);
        }

        if (
            $primaryKey === null
            && !$isExtender
        ) {
            throw MissingPrimaryKeyException::noPrimaryKey($entityClass);
        }

        $indexAttributes = $reflection->getAttributes(Index::class);
        foreach ($indexAttributes as $indexAttr) {
            $index = $indexAttr->newInstance();
            $this->assertColumnsExist(
                $index->columns,
                '#[Index]',
                $index->name !== null ? "'$index->name'" : 'on (' . implode(', ', $index->columns) . ')',
                $entityClass,
                $isExtender,
                $columns,
                $properties,
            );
            foreach ($properties as $propertyName => $propertyMetadata) {
                if (
                    $propertyMetadata->encrypted
                    && (in_array($propertyMetadata->columnName, $index->columns, true)
                        || in_array($propertyName, $index->columns, true))

                ) {
                    throw EntityException::encryptedUniqueOrIndexed(
                        entityClass: $entityClass,
                        property: $propertyName,
                    );
                }
            }
            $indexes[] = new IndexMetadata(
                $index->columns,
                $index->unique,
                $index->where,
                $index->name,
            );
        }

        $foreignKeys = [];
        foreach ($reflection->getAttributes(ForeignKey::class) as $foreignKeyAttr) {
            $foreignKey = $foreignKeyAttr->newInstance();
            $this->validateForeignKey($foreignKey, $entityClass, $isExtender, $columns, $properties);
            $foreignKeys[] = new ForeignKeyMetadata(
                $foreignKey->columns,
                $foreignKey->references,
                $foreignKey->referencedColumns,
                $foreignKey->onDelete,
                $foreignKey->onUpdate,
                $foreignKey->name,
            );
        }

        [$createdAtProperty, $updatedAtProperty] = $this->resolveTimestamps(
            $reflection,
            $entityClass,
            $isExtender,
            $properties,
        );

        $metadata = new EntityMetadata(
            $entityClass,
            $tableName,
            $primaryKey ?? '',
            $properties,
            $columns,
            $indexes,
            $relationships,
            $tableAttr->extends,
            createdAtProperty: $createdAtProperty,
            updatedAtProperty: $updatedAtProperty,
            unmanagedIndexes: $tableAttr->unmanagedIndexes,
            foreignKeys: $foreignKeys,
        );

        $this->cache[$entityClass] = $metadata;

        return $metadata;
    }

    /**
     * Reject a #[ForeignKey] that the attribute and the entity's own columns show is invalid.
     *
     * Extenders may reference columns of the parent entity, so column existence is only checked on non-extenders.
     *
     * @param class-string $entityClass
     * @param array<ColumnMetadata> $columns
     * @param array<string, PropertyMetadata> $properties
     *
     * @throws EntityException
     */
    private function validateForeignKey(
        ForeignKey $foreignKey,
        string $entityClass,
        bool $isExtender,
        array $columns,
        array $properties,
    ): void {
        if ($foreignKey->columns === []) {
            throw EntityException::foreignKeyWithoutColumns(
                entityClass: $entityClass,
                referencedTable: $foreignKey->references,
            );
        }

        $description = $foreignKey->name !== null
            ? "'$foreignKey->name'"
            : 'on (' . implode(', ', $foreignKey->columns) . ')';

        if (count($foreignKey->columns) !== count($foreignKey->referencedColumns)) {
            throw EntityException::foreignKeyColumnCountMismatch(
                entityClass: $entityClass,
                foreignKeyName: $description,
                columnCount: count($foreignKey->columns),
                referencedColumnCount: count($foreignKey->referencedColumns),
            );
        }

        $this->assertColumnsExist(
            $foreignKey->columns,
            '#[ForeignKey]',
            $description,
            $entityClass,
            $isExtender,
            $columns,
            $properties,
        );
    }

    /**
     * Reject a class-level attribute naming a column the entity does not declare.
     *
     * Extenders may name columns of the parent entity, so the check is skipped for them. SchemaRegistry checks
     * extenders against the merged table instead.
     *
     * @param array<string> $attributeColumns
     * @param class-string $entityClass
     * @param array<ColumnMetadata> $columns
     * @param array<string, PropertyMetadata> $properties
     *
     * @throws EntityException
     */
    private function assertColumnsExist(
        array $attributeColumns,
        string $attribute,
        string $declarationName,
        string $entityClass,
        bool $isExtender,
        array $columns,
        array $properties,
    ): void {
        if ($isExtender) {
            return;
        }

        $columnNames = array_map(fn (ColumnMetadata $column) => $column->name, $columns);
        $missingColumn = array_find(
            $attributeColumns,
            fn (string $column) => !in_array($column, $columnNames, true),
        );

        if ($missingColumn !== null) {
            throw EntityException::unknownAttributeColumn(
                entityClass: $entityClass,
                attribute: $attribute,
                declarationName: $declarationName,
                column: $missingColumn,
                suggestedColumn: isset($properties[$missingColumn]) ? $properties[$missingColumn]->columnName : null,
            );
        }
    }

    /**
     * Resolve and validate #[Timestamps] into [createdAt, updatedAt] property names.
     *
     * @param ReflectionClass<covariant object> $reflection
     * @param array<string, PropertyMetadata> $properties
     * @return array{0: ?string, 1: ?string}
     *
     * @throws EntityException
     */
    private function resolveTimestamps(
        ReflectionClass $reflection,
        string $entityClass,
        bool $isExtender,
        array $properties,
    ): array {
        $attributes = $reflection->getAttributes(Timestamps::class);

        if ($attributes === []) {
            return [null, null];
        }

        if ($isExtender) {
            throw EntityException::timestampsOnExtender($entityClass);
        }

        $timestamps = $attributes[0]->newInstance();

        if (
            $timestamps->createdAt === null
            && $timestamps->updatedAt === null
        ) {
            throw EntityException::timestampsWithoutProperties($entityClass);
        }

        foreach (['createdAt' => $timestamps->createdAt, 'updatedAt' => $timestamps->updatedAt] as $role => $name) {
            if (
                $name !== null
                && ($properties[$name] ?? null)?->type !== DateTimeImmutable::class
            ) {
                throw EntityException::invalidTimestampProperty(
                    entityClass: $entityClass,
                    property: $name,
                    role: $role,
                );
            }
        }

        return [$timestamps->createdAt, $timestamps->updatedAt];
    }

    /**
     * Validate a #[Column(generated: true)] property: only a primary key the
     * database fills through its default can be generated.
     *
     * @param class-string $entityClass
     *
     * @throws EntityException
     */
    private function validateGeneratedColumn(
        string $entityClass,
        string $propertyName,
        Column $columnAttr,
    ): void {
        if (!$columnAttr->primaryKey) {
            throw EntityException::generatedWithoutPrimaryKey(entityClass: $entityClass, property: $propertyName);
        }

        if ($columnAttr->autoIncrement) {
            throw EntityException::generatedWithAutoIncrement(entityClass: $entityClass, property: $propertyName);
        }

        if ($columnAttr->default === null) {
            throw EntityException::generatedWithoutDefault(entityClass: $entityClass, property: $propertyName);
        }
    }

    /**
     * Validate an #[Encrypted] property at parse time. Never instantiates the encryptor.
     *
     * @param class-string $entityClass
     *
     * @throws EntityException
     */
    private function validateEncryptedProperty(
        string $entityClass,
        string $propertyName,
        Column $columnAttr,
        bool $hasCast,
    ): void {
        if ($hasCast) {
            throw EntityException::castAndEncryptedConflict(entityClass: $entityClass, property: $propertyName);
        }

        if ($columnAttr->primaryKey) {
            throw EntityException::encryptedPrimaryKey(entityClass: $entityClass, property: $propertyName);
        }

        if ($columnAttr->unique) {
            throw EntityException::encryptedUniqueOrIndexed(entityClass: $entityClass, property: $propertyName);
        }

        if (
            $columnAttr->type !== null
            && $columnAttr->type !== 'text'
        ) {
            throw EntityException::encryptedColumnTypeMismatch(
                entityClass: $entityClass,
                property: $propertyName,
                columnType: $columnAttr->type,
            );
        }

        if (!interface_exists(EncryptorInterface::class)) {
            throw EntityException::encryptionNotInstalled(entityClass: $entityClass, property: $propertyName);
        }

        if (!$this->hasEncryptor()) {
            throw EntityException::encryptorNotBound(entityClass: $entityClass, property: $propertyName);
        }
    }

    /**
     * Whether an encryptor is bound (bind()) or registered (instance()) in the container.
     */
    private function hasEncryptor(): bool
    {
        return $this->container !== null
            && ($this->container->has(EncryptorInterface::class)
                || $this->container->resolvedInstances(EncryptorInterface::class) !== []);
    }

    /**
     * Link extenders to the cached parent metadata, replacing the cached instance.
     *
     * @param class-string $parentClass
     * @param array<class-string> $extenders
     *
     * @return EntityMetadata<Entity>
     * @throws EntityException|HiddenPropertyException|MissingPrimaryKeyException
     */
    public function linkExtenders(
        string $parentClass,
        array $extenders,
    ): EntityMetadata {
        $parentMetadata = $this->parse($parentClass);
        $linked = $parentMetadata->withExtenders($extenders);
        $this->cache[$parentClass] = $linked;

        return $linked;
    }

    /**
     * Scan a list of entity classes and link any extenders to their parent metadata.
     *
     * @param array<class-string> $entityClasses
     *
     * @throws EntityException|HiddenPropertyException|MissingPrimaryKeyException|ReflectionException
     */
    public function linkExtendersFrom(
        array $entityClasses,
    ): void {
        $extenders = [];

        foreach ($entityClasses as $entityClass) {
            $reflection = new ReflectionClass($entityClass);
            $tableAttrs = $reflection->getAttributes(Table::class);

            if ($tableAttrs === []) {
                continue;
            }

            $tableAttr = $tableAttrs[0]->newInstance();

            if ($tableAttr->extends !== null) {
                $extenders[$tableAttr->extends][] = $entityClass;
            }
        }

        foreach ($extenders as $parentClass => $extenderClasses) {
            if (!class_exists($parentClass, true)) {
                throw EntityException::extenderParentClassNotFound(
                    entityClass: $extenderClasses[0],
                    parentClass: $parentClass,
                );
            }

            $this->linkExtenders($parentClass, $extenderClasses);
        }
    }

    /**
     * Clear the metadata cache.
     */
    public function clearCache(): void
    {
        $this->cache = [];
    }

    /**
     * Validate that the entity class is properly configured.
     *
     * @param ReflectionClass<covariant object> $reflection
     * @param class-string $entityClass
     *
     * @throws EntityException
     */
    private function validateEntity(
        ReflectionClass $reflection,
        string $entityClass,
    ): void {
        if (!$reflection->isSubclassOf(Entity::class)) {
            throw EntityException::notExtendsEntity($entityClass);
        }

        $tableAttributes = $reflection->getAttributes(Table::class);
        if (count($tableAttributes) === 0) {
            throw EntityException::missingTableAttribute($entityClass);
        }

        $tableAttr = $tableAttributes[0]->newInstance();

        if (
            $tableAttr->name === null
            && $tableAttr->extends === null
        ) {
            throw EntityException::missingNameAndExtends($entityClass);
        }

        if ($tableAttr->extends !== null) {
            if ($tableAttr->name !== null) {
                throw EntityException::extenderDeclaresOwnName($entityClass);
            }

            $parentClass = $tableAttr->extends;

            if (!class_exists($parentClass)) {
                throw EntityException::extenderParentClassNotFound(
                    entityClass: $entityClass,
                    parentClass: $parentClass,
                );
            }

            if (!is_a($parentClass, Entity::class, true)) {
                throw EntityException::extenderParentNotEntity(entityClass: $entityClass, parentClass: $parentClass);
            }

            $parentReflection = new ReflectionClass($parentClass);
            $parentTableAttrs = $parentReflection->getAttributes(Table::class);
            if (count($parentTableAttrs) > 0) {
                $parentTableAttr = $parentTableAttrs[0]->newInstance();
                if ($parentTableAttr->extends !== null) {
                    throw EntityException::chainedExtensionNotSupported(
                        entityClass: $entityClass,
                        parentClass: $parentClass,
                    );
                }
            }
        }
    }

    /**
     * Extract the table name from the #[Table] attribute.
     *
     * @param ReflectionClass<covariant object> $reflection
     *
     * @throws EntityException|HiddenPropertyException|MissingPrimaryKeyException
     */
    private function extractTableName(
        ReflectionClass $reflection,
    ): string {
        $tableAttr = $reflection->getAttributes(Table::class)[0]->newInstance();

        if ($tableAttr->extends !== null) {
            return $this->parse($tableAttr->extends)->tableName;
        }

        return $tableAttr->name;
    }

    /**
     * Convert a camelCase property name to snake_case for use as a column name.
     */
    private function camelToSnakeCase(
        string $name,
    ): string {
        $result = (string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $name);
        $result = (string) preg_replace('/([A-Z]+)([A-Z][a-z])/', '$1_$2', $result);

        return strtolower($result);
    }

    /**
     * Extract relationship metadata from a property, or return null if none.
     *
     * @param class-string $entityClass
     * @throws EntityException
     */
    private function extractRelationship(
        ReflectionProperty $property,
        string $entityClass,
    ): ?RelationshipMetadata {
        $propertyName = $property->getName();

        $hasOneAttrs = $property->getAttributes(HasOne::class);
        $hasManyAttrs = $property->getAttributes(HasMany::class);
        $belongsToAttrs = $property->getAttributes(BelongsTo::class);
        $belongsToManyAttrs = $property->getAttributes(BelongsToMany::class);

        $hasRelationship = count($hasOneAttrs) > 0
            || count($hasManyAttrs) > 0
            || count($belongsToAttrs) > 0
            || count($belongsToManyAttrs) > 0;

        if (!$hasRelationship) {
            return null;
        }

        if (count($property->getAttributes(Column::class)) > 0) {
            throw EntityException::columnAndRelationshipConflict(entityClass: $entityClass, property: $propertyName);
        }

        if (count($hasOneAttrs) > 0) {
            $attr = $hasOneAttrs[0]->newInstance();
            $this->validateRelationshipEntityClass($attr->entityClass, $entityClass, $propertyName);
            $this->validateSingularPropertyType($property, $entityClass, $propertyName);

            return new RelationshipMetadata(
                $propertyName,
                RelationshipType::HasOne,
                $attr->entityClass,
                $attr->foreignKey,
            );
        }

        if (count($hasManyAttrs) > 0) {
            $attr = $hasManyAttrs[0]->newInstance();
            $this->validateRelationshipEntityClass($attr->entityClass, $entityClass, $propertyName);
            $this->validateCollectionPropertyType($property, $entityClass, $propertyName);

            return new RelationshipMetadata(
                $propertyName,
                RelationshipType::HasMany,
                $attr->entityClass,
                $attr->foreignKey,
            );
        }

        if (count($belongsToAttrs) > 0) {
            $attr = $belongsToAttrs[0]->newInstance();
            $this->validateRelationshipEntityClass($attr->entityClass, $entityClass, $propertyName);
            $this->validateSingularPropertyType($property, $entityClass, $propertyName);

            return new RelationshipMetadata(
                $propertyName,
                RelationshipType::BelongsTo,
                $attr->entityClass,
                $attr->foreignKey,
            );
        }

        if (count($belongsToManyAttrs) > 0) {
            $attr = $belongsToManyAttrs[0]->newInstance();
            $this->validateRelationshipEntityClass($attr->entityClass, $entityClass, $propertyName);
            $this->validateCollectionPropertyType($property, $entityClass, $propertyName);

            return new RelationshipMetadata(
                $propertyName,
                RelationshipType::BelongsToMany,
                $attr->entityClass,
                $attr->foreignKey,
                $attr->relatedKey,
                $attr->pivotClass,
            );
        }

        return null;
    }

    /**
     * Validate that the related entity class extends Entity.
     *
     * @param class-string $relatedClass
     * @param class-string $entityClass
     * @throws EntityException
     */
    private function validateRelationshipEntityClass(
        string $relatedClass,
        string $entityClass,
        string $propertyName,
    ): void {
        if (!is_a($relatedClass, Entity::class, true)) {
            throw EntityException::relationshipEntityNotEntity(
                entityClass: $entityClass,
                property: $propertyName,
                relatedClass: $relatedClass,
            );
        }
    }

    /**
     * Validate that a singular (HasOne/BelongsTo) property is a nullable Entity type.
     *
     * @param class-string $entityClass
     * @throws EntityException
     */
    private function validateSingularPropertyType(
        ReflectionProperty $property,
        string $entityClass,
        string $propertyName,
    ): void {
        $type = $property->getType();

        if (!$type instanceof ReflectionNamedType) {
            throw EntityException::singularRelationshipTypeMismatch(
                entityClass: $entityClass,
                property: $propertyName,
            );
        }

        $typeName = $type->getName();
        if (
            !$type->allowsNull()
            || !is_a($typeName, Entity::class, true)
        ) {
            throw EntityException::singularRelationshipTypeMismatch(
                entityClass: $entityClass,
                property: $propertyName,
            );
        }
    }

    /**
     * Validate that a collection (HasMany/BelongsToMany) property is an array type.
     *
     * @param class-string $entityClass
     * @throws EntityException
     */
    private function validateCollectionPropertyType(
        ReflectionProperty $property,
        string $entityClass,
        string $propertyName,
    ): void {
        $type = $property->getType();

        if (
            !$type instanceof ReflectionNamedType
            || (
                $type->getName() !== 'array'
                && !is_a($type->getName(), EntityCollection::class, true)
            )
        ) {
            throw EntityException::collectionRelationshipTypeMismatch(
                entityClass: $entityClass,
                property: $propertyName,
            );
        }
    }

    /**
     * Infer the database type from a PHP type, in this order: the scalar and array
     * map, varchar for any other type a cast converts, datetime for DateTimeImmutable,
     * and integer or varchar for a backed enum, by its backing type.
     *
     * @param class-string $entityClass
     *
     * @throws EntityException
     */
    private function inferDatabaseType(
        string $entityClass,
        string $propertyName,
        string $phpType,
        bool $hasCast,
    ): string {
        if (isset(self::TYPE_MAP[$phpType])) {
            return self::TYPE_MAP[$phpType];
        }

        if ($hasCast) {
            return 'varchar';
        }

        if ($phpType === DateTimeImmutable::class) {
            return 'datetime';
        }

        if (is_subclass_of($phpType, BackedEnum::class)) {
            return new ReflectionEnum($phpType)->getBackingType()?->getName() === 'int' ? 'integer' : 'varchar';
        }

        throw EntityException::columnTypeNotInferable(
            entityClass: $entityClass,
            property: $propertyName,
            phpType: $phpType,
        );
    }
}
