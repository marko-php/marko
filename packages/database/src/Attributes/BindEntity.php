<?php

declare(strict_types=1);

namespace Marko\Database\Attributes;

use Attribute;
use Marko\Core\Container\ContainerInterface;
use Marko\Database\Entity\Entity;
use Marko\Database\Exceptions\EntityNotFoundException;
use Marko\Database\Exceptions\RepositoryException;
use Marko\Database\Repository\Repository;
use Marko\Database\Routing\RouteBindingScopeInterface;
use Marko\Routing\Attributes\ResolvesParameterInterface;
use Marko\Routing\Exceptions\RouteException;
use Marko\Routing\Http\Request;
use Marko\Routing\RouteDefinition;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionUnionType;
use Throwable;

/**
 * Gives a controller action the entity that a route parameter names.
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
readonly class BindEntity implements ResolvesParameterInterface
{
    private const array COLUMN_TYPES = ['integer', 'int', 'smallint', 'tinyint', 'bigint', 'uuid', 'varchar', 'string', 'char', 'text'];

    private const array INTEGER_COLUMN_TYPES = ['integer', 'int', 'smallint', 'tinyint', 'bigint'];

    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    /**
     * @param class-string<Repository<covariant Entity>> $repository
     * @param ?string $by Entity property to look up; null is the primary key
     * @param ?string $param Route parameter; null is the name of the controller parameter
     * @param ?class-string<RouteBindingScopeInterface> $scope
     */
    public function __construct(
        public string $repository,
        public ?string $by = null,
        public ?string $param = null,
        public ?string $scope = null,
    ) {}

    /**
     * @throws RouteException
     */
    public function validate(
        ReflectionParameter $parameter,
        RouteDefinition $route,
    ): void {
        $this->assertConfiguration($parameter, $route);

        if (!in_array($this->routeParameter($parameter), $route->parameters, true)) {
            throw $this->missingRouteParameter($parameter, $route);
        }
    }

    /**
     * @throws Throwable
     */
    public function resolve(
        ReflectionParameter $parameter,
        array $routeParameters,
        Request $request,
        ContainerInterface $container,
    ): Entity {
        $this->assertConfiguration($parameter);

        if (!array_key_exists($this->routeParameter($parameter), $routeParameters)) {
            throw $this->missingRouteParameter($parameter);
        }

        $value = $routeParameters[$this->routeParameter($parameter)];
        $lookup = $this->lookupValue($value);

        if ($lookup === null) {
            throw $this->notFound($value);
        }

        $repository = $container->get($this->repository);
        $entity = $this->by === null
            ? $repository->findOrFail($lookup)
            : $repository->findOneByOrFail([$this->by => $lookup]);

        if (
            $this->scope !== null
            && !$container->get($this->scope)->allows($entity, $request)
        ) {
            throw $this->notFound($lookup);
        }

        return $entity;
    }

    /**
     * @throws RouteException
     */
    private function assertConfiguration(
        ReflectionParameter $parameter,
        ?RouteDefinition $route = null,
    ): void {
        $this->assertRepository($parameter, $route);
        $this->assertEntityClass($parameter, $route);
        $this->assertParameterType($parameter, $route);
        $this->assertLookupProperty($parameter, $route);
        $this->assertBindableProperty($parameter, $route);
        $this->assertScope($parameter, $route);
    }

    /**
     * @throws RouteException
     */
    private function assertRepository(
        ReflectionParameter $parameter,
        ?RouteDefinition $route,
    ): void {
        if (interface_exists($this->repository)) {
            throw $this->invalid(
                $parameter,
                "'$this->repository' is an interface, which has no ENTITY_CLASS",
                'Name the concrete repository class: a #[Preference] on it still applies',
                $route,
            );
        }

        if (!class_exists($this->repository)) {
            throw $this->invalid(
                $parameter,
                "the repository class '$this->repository' does not exist",
                'Name the concrete repository class and check that it is imported',
                $route,
            );
        }

        if (!is_subclass_of($this->repository, Repository::class)) {
            throw $this->invalid(
                $parameter,
                "'$this->repository' does not extend " . Repository::class,
                'Name a repository class that extends ' . Repository::class,
                $route,
            );
        }

        if (new ReflectionClass($this->repository)->isAbstract()) {
            throw $this->invalid(
                $parameter,
                "'$this->repository' is abstract, so it cannot be built",
                'Name the concrete repository class: a #[Preference] on it still applies',
                $route,
            );
        }
    }

    /**
     * @throws RouteException
     */
    private function assertEntityClass(
        ReflectionParameter $parameter,
        ?RouteDefinition $route,
    ): void {
        if ($this->entityClass() === '') {
            throw $this->invalid(
                $parameter,
                "'$this->repository' has no ENTITY_CLASS",
                'Set the ENTITY_CLASS constant of the repository to its entity class',
                $route,
            );
        }

        if (!is_subclass_of($this->entityClass(), Entity::class)) {
            throw $this->invalid(
                $parameter,
                "ENTITY_CLASS '{$this->entityClass()}' of '$this->repository' does not extend " . Entity::class,
                'Set the ENTITY_CLASS constant of the repository to an entity class',
                $route,
            );
        }
    }

    /**
     * @throws RouteException
     */
    private function assertParameterType(
        ReflectionParameter $parameter,
        ?RouteDefinition $route,
    ): void {
        $type = $parameter->getType();
        $entityClass = $this->entityClass();
        $isEntityType = $type instanceof ReflectionNamedType
            && is_a($entityClass, $type->getName(), true);

        $reason = match (true) {
            $type === null => 'it has no type, so it does not name one entity class',
            !$type instanceof ReflectionNamedType => "its type '$type' is a union or intersection, so it does not name one entity class",
            !$isEntityType => "its type '$type' is not the entity class '$entityClass' of '$this->repository' or a parent of it",
            default => null,
        };

        if ($reason !== null) {
            throw $this->invalid(
                $parameter,
                $reason,
                "Declare the parameter as $entityClass or a parent type of it",
                $route,
            );
        }
    }

    /**
     * @throws RouteException
     */
    private function assertLookupProperty(
        ReflectionParameter $parameter,
        ?RouteDefinition $route,
    ): void {
        $property = $this->lookupProperty();
        $entityClass = $this->entityClass();
        $hasColumn = $property !== null
            && $this->has($property, Column::class);
        $lacksPrimaryKey = $property === null
            && $this->by === null;

        $reason = match (true) {
            $lacksPrimaryKey => "the entity '$entityClass' has no public property with #[Column(primaryKey: true)]",
            $property === null => "the entity '$entityClass' has no property '$this->by'",
            !$property->isPublic() => "the property '$this->by' of '$entityClass' is not public, and only public properties are mapped to columns",
            !$hasColumn => "the property '$this->by' of '$entityClass' has no #[Column]",
            default => null,
        };

        if ($reason !== null) {
            throw $this->invalid(
                $parameter,
                $reason,
                'Set by: to a public entity property that has a #[Column], or leave it out to look up the primary key',
                $route,
            );
        }
    }

    /**
     * @throws RouteException
     */
    private function assertBindableProperty(
        ReflectionParameter $parameter,
        ?RouteDefinition $route,
    ): void {
        $property = $this->lookupProperty();
        $name = "the property '{$property->getName()}' of '{$this->entityClass()}'";
        $columnType = $this->columnType($property);
        $hasCast = $this->has($property, Cast::class);
        $isEncrypted = $this->has($property, Encrypted::class);
        $hasBindableType = array_diff($this->typeNames($property), ['int', 'string', 'null']) === [];
        $hasColumnType = in_array($columnType, self::COLUMN_TYPES, true);
        $isIntOnOtherColumn = $this->isInt($property)
            && !in_array($columnType, self::INTEGER_COLUMN_TYPES, true);

        $reason = match (true) {
            $hasCast => "$name has a #[Cast], which expects the PHP value and not the text of a URL",
            $isEncrypted => "$name is #[Encrypted], so the database holds a different value than the URL",
            $property->getType() === null => "$name has no type, and only int, string or a union of them can be bound",
            !$hasBindableType => "$name has the type '{$property->getType()}', and only int, string or a union of them can be bound",
            $columnType === null => "$name has a union type and no #[Column(type:)], so its column type is not known",
            !$hasColumnType => "$name has the column type '$columnType', which cannot be bound from a URL value",
            $isIntOnOtherColumn => "$name is an int on the column type '$columnType', and an int needs an integer column type",
            default => null,
        };

        if ($reason !== null) {
            throw $this->invalid(
                $parameter,
                $reason,
                'Look up by a property with a plain int or string column and no #[Cast], or load the entity in the action',
                $route,
            );
        }
    }

    /**
     * @throws RouteException
     */
    private function assertScope(
        ReflectionParameter $parameter,
        ?RouteDefinition $route,
    ): void {
        if (
            $this->scope !== null
            && !is_a($this->scope, RouteBindingScopeInterface::class, true)
        ) {
            throw $this->invalid(
                $parameter,
                "the scope '$this->scope' does not implement " . RouteBindingScopeInterface::class,
                'Name a class that implements ' . RouteBindingScopeInterface::class . ', or leave scope: out',
                $route,
            );
        }
    }

    private function missingRouteParameter(
        ReflectionParameter $parameter,
        ?RouteDefinition $route = null,
    ): RouteException {
        return $this->invalid(
            $parameter,
            "the route has no parameter '{$this->routeParameter($parameter)}'",
            'Name a parameter of the route path with param:, or rename the controller parameter to match one',
            $route,
        );
    }

    private function routeParameter(
        ReflectionParameter $parameter,
    ): string {
        return $this->param ?? $parameter->getName();
    }

    private function invalid(
        ReflectionParameter $parameter,
        string $reason,
        string $suggestion,
        ?RouteDefinition $route = null,
    ): RouteException {
        return RouteException::invalidParameterAttribute(
            parameter: $parameter,
            attribute: self::class,
            reason: $reason,
            suggestion: $suggestion,
            route: $route,
        );
    }

    /**
     * The value for the query, or null when the column cannot hold the route value.
     *
     * The column type was checked by assertConfiguration(), so an unknown type throws UnhandledMatchError.
     */
    private function lookupValue(
        string $value,
    ): int|string|null {
        return match ($this->columnType($this->lookupProperty())) {
            'integer', 'int' => $this->integer($value, -2147483648, 2147483647),
            'smallint', 'tinyint' => $this->integer($value, -32768, 32767),
            'bigint' => $this->integer($value, PHP_INT_MIN, PHP_INT_MAX),
            'uuid' => preg_match(self::UUID_PATTERN, $value) === 1 ? $value : null,
            'varchar', 'string', 'char', 'text' => preg_match('//u', $value) === 1 ? $value : null,
        };
    }

    private function integer(
        string $value,
        int $min,
        int $max,
    ): ?int {
        $integer = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);

        return $integer === false ? null : $integer;
    }

    private function notFound(
        int|string $value,
    ): EntityNotFoundException {
        if ($this->by !== null) {
            return RepositoryException::entityNotFoundBy(entityClass: $this->entityClass(), properties: [$this->by]);
        }

        return RepositoryException::entityNotFound(entityClass: $this->entityClass(), id: $value);
    }

    private function lookupProperty(): ?ReflectionProperty
    {
        $entity = new ReflectionClass($this->entityClass());

        if ($this->by !== null) {
            return $entity->hasProperty($this->by) ? $entity->getProperty($this->by) : null;
        }

        return array_find(
            $entity->getProperties(ReflectionProperty::IS_PUBLIC),
            fn (ReflectionProperty $property): bool => $this->column($property)->primaryKey ?? false,
        );
    }

    /**
     * @param class-string $attribute
     */
    private function has(
        ReflectionProperty $property,
        string $attribute,
    ): bool {
        return $property->getAttributes($attribute) !== [];
    }

    private function column(
        ReflectionProperty $property,
    ): ?Column {
        return ($property->getAttributes(Column::class)[0] ?? null)?->newInstance();
    }

    private function isInt(
        ReflectionProperty $property,
    ): bool {
        return array_values(array_diff($this->typeNames($property), ['null'])) === ['int'];
    }

    /**
     * @return list<string>
     */
    private function typeNames(
        ReflectionProperty $property,
    ): array {
        /** @var ReflectionNamedType|ReflectionUnionType|ReflectionIntersectionType|null $type */
        $type = $property->getType();

        if ($type === null) {
            return [];
        }

        $types = $type instanceof ReflectionNamedType ? [$type] : $type->getTypes();

        return array_map(fn (ReflectionNamedType $named): string => $named->getName(), $types);
    }

    /**
     * The column type of #[Column(type:)] without its length, or the one an int or string property gets by default.
     */
    private function columnType(
        ReflectionProperty $property,
    ): ?string {
        $type = $this->column($property)?->type;

        if ($type !== null) {
            return strtolower(preg_replace('/\(.*\)$/', '', $type));
        }

        return match (array_values(array_diff($this->typeNames($property), ['null']))) {
            ['int'] => 'integer',
            ['string'] => 'varchar',
            default => null,
        };
    }

    /**
     * @return class-string<Entity>|'' The empty string when the repository does not set ENTITY_CLASS
     */
    private function entityClass(): string
    {
        return new ReflectionClass($this->repository)->getConstant('ENTITY_CLASS');
    }
}
