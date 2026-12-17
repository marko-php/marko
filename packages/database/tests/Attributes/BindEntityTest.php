<?php

declare(strict_types=1);

namespace Marko\Database\Tests\Attributes;

use Closure;
use Marko\Core\Container\Container;
use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Discovery\ClassFileParser;
use Marko\Core\Module\ModuleManifest;
use Marko\Database\Attributes\BindEntity;
use Marko\Database\Attributes\Cast;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Encrypted;
use Marko\Database\Attributes\Table;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\StatementInterface;
use Marko\Database\Entity\Entity;
use Marko\Database\Entity\EntityHydrator;
use Marko\Database\Entity\EntityMetadataFactory;
use Marko\Database\Exceptions\EntityNotFoundException;
use Marko\Database\Repository\Repository;
use Marko\Database\Routing\RouteBindingScopeInterface;
use Marko\Routing\Exceptions\RouteException;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Routing\RouteCollection;
use Marko\Routing\RouteCollector;
use Marko\Routing\RouteDefinition;
use Marko\Routing\RouteMatcher;
use Marko\Routing\Router;
use ReflectionParameter;
use RuntimeException;
use stdClass;
use Throwable;

#[Table('be_shows')]
class BeShow extends Entity
{
    /** @noinspection PhpUnused */
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    /** @noinspection PhpUnused */
    #[Column]
    public string $slug = '';

    /** @noinspection PhpUnused */
    #[Column(type: 'uuid')]
    public string $uuid = '';

    /** @noinspection PhpUnused */
    #[Column(name: 'show_title')]
    public string $title = '';

    /** @noinspection PhpUnused */
    #[Column(type: 'bigint')]
    public string $code = '';

    /** @noinspection PhpUnused */
    #[Column]
    public int $views = 0;

    /** @noinspection PhpUnused */
    #[Column(type: 'char(26)')]
    public string $ulid = '';

    /** @noinspection PhpUnused */
    #[Column(type: 'bigint')]
    public int|string $reference = 0;
}

class BeShowRepository extends Repository
{
    protected const string ENTITY_CLASS = BeShow::class;
}

interface BeShowRepositoryInterface {}

enum BeStatus: string
{
    case Live = 'live';
}

#[Table('be_typed_shows')]
class BeTypedShow extends Entity
{
    /** @noinspection PhpUnused */
    #[Column]
    #[Cast(stdClass::class)]
    public string $casted = '';

    /** @noinspection PhpUnused */
    #[Column]
    #[Encrypted]
    public string $secret = '';

    /** @noinspection PhpUnused */
    #[Column]
    public BeStatus $status = BeStatus::Live;

    /** @noinspection PhpUnused */
    #[Column(type: 'timestamp')]
    public string $airedAt = '';

    /** @noinspection PhpUnused */
    #[Column]
    public int|string $either = 0;

    /** @noinspection PhpUnused */
    #[Column(type: 'varchar')]
    public int $count = 0;

    /** @noinspection PhpUnused */
    #[Column]
    public $loose = null;
}

class BeTypedShowRepository extends Repository
{
    protected const string ENTITY_CLASS = BeTypedShow::class;
}

#[Table('be_odd_shows')]
class BeOddShow extends Entity
{
    /** @noinspection PhpUnused */
    #[Column]
    protected string $hidden = '';

    /** @noinspection PhpUnused */
    public string $plain = '';
}

class BeOddShowRepository extends Repository
{
    protected const string ENTITY_CLASS = BeOddShow::class;
}

class BeNoEntityRepository extends Repository {}

class BeNotEntityRepository extends Repository
{
    protected const string ENTITY_CLASS = stdClass::class;
}

abstract class BeAbstractShowRepository extends Repository
{
    protected const string ENTITY_CLASS = BeShow::class;
}

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class BePrimaryKeyController
{
    public mixed $received = 'not called';

    public function action(
        #[BindEntity(BeShowRepository::class)] BeShow $show,
    ): Response {
        $this->received = $show;

        return new Response('OK');
    }
}

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class BeUuidController
{
    public mixed $received = 'not called';

    public function action(
        #[BindEntity(BeShowRepository::class, by: 'uuid', param: 'token')] BeShow $show,
    ): Response {
        $this->received = $show;

        return new Response('OK');
    }
}

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class BeSlugController
{
    public mixed $received = 'not called';

    public function action(
        #[BindEntity(BeShowRepository::class, by: 'slug')] BeShow $show,
    ): Response {
        $this->received = $show;

        return new Response('OK');
    }
}

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class BeCodeController
{
    public mixed $received = 'not called';

    public function action(
        #[BindEntity(BeShowRepository::class, by: 'code')] BeShow $show,
    ): Response {
        $this->received = $show;

        return new Response('OK');
    }
}

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class BeViewsController
{
    public mixed $received = 'not called';

    public function action(
        #[BindEntity(BeShowRepository::class, by: 'views')] BeShow $show,
    ): Response {
        $this->received = $show;

        return new Response('OK');
    }
}

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class BeShowUuidController
{
    public mixed $received = 'not called';

    public function action(
        #[BindEntity(BeShowRepository::class, by: 'uuid')] BeShow $show,
    ): Response {
        $this->received = $show;

        return new Response('OK');
    }
}

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class BeUlidController
{
    public mixed $received = 'not called';

    public function action(
        #[BindEntity(BeShowRepository::class, by: 'ulid')] BeShow $show,
    ): Response {
        $this->received = $show;

        return new Response('OK');
    }
}

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class BeTitleController
{
    public mixed $received = 'not called';

    public function action(
        #[BindEntity(BeShowRepository::class, by: 'title')] BeShow $show,
    ): Response {
        $this->received = $show;

        return new Response('OK');
    }
}

#[Table('be_small_shows')]
class BeSmallShow extends Entity
{
    /** @noinspection PhpUnused */
    #[Column(primaryKey: true, type: 'smallint')]
    public ?int $id = null;
}

class BeSmallShowRepository extends Repository
{
    protected const string ENTITY_CLASS = BeSmallShow::class;
}

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class BeSmallController
{
    public mixed $received = 'not called';

    public function action(
        #[BindEntity(BeSmallShowRepository::class)] BeSmallShow $show,
    ): Response {
        $this->received = $show;

        return new Response('OK');
    }
}

#[Table('be_big_shows')]
class BeBigShow extends Entity
{
    /** @noinspection PhpUnused */
    #[Column(primaryKey: true, type: 'bigint')]
    public ?int $id = null;
}

class BeBigShowRepository extends Repository
{
    protected const string ENTITY_CLASS = BeBigShow::class;
}

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class BeBigController
{
    public mixed $received = 'not called';

    public function action(
        #[BindEntity(BeBigShowRepository::class)] BeBigShow $show,
    ): Response {
        $this->received = $show;

        return new Response('OK');
    }
}

class BeRecordingScope implements RouteBindingScopeInterface
{
    public ?Entity $asked = null;

    public ?Request $request = null;

    public function allows(
        Entity $entity,
        Request $request,
    ): bool {
        $this->asked = $entity;
        $this->request = $request;

        return true;
    }
}

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class BeScopedController
{
    public mixed $received = 'not called';

    public function action(
        #[BindEntity(BeShowRepository::class, scope: BeRecordingScope::class)] BeShow $show,
    ): Response {
        $this->received = $show;

        return new Response('OK');
    }
}

class BeRefusingScope implements RouteBindingScopeInterface
{
    public int $asked = 0;

    public function allows(
        Entity $entity,
        Request $request,
    ): bool {
        $this->asked++;

        return false;
    }
}

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class BeRefusedController
{
    public mixed $received = 'not called';

    public function action(
        #[BindEntity(BeShowRepository::class, scope: BeRefusingScope::class)] BeShow $show,
    ): Response {
        $this->received = $show;

        return new Response('OK');
    }
}

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class BeRefusedByController
{
    public mixed $received = 'not called';

    public function action(
        #[BindEntity(BeShowRepository::class, by: 'slug', scope: BeRefusingScope::class)] BeShow $show,
    ): Response {
        $this->received = $show;

        return new Response('OK');
    }
}

/**
 * Call resolve() of the attribute on the first parameter of `$controller::action()` with `$value` as route value `show`.
 *
 * @param array<array<string, mixed>> $rows
 */
function resolveBindEntityDirectly(
    string $controller,
    array $rows,
    string $value,
    BeRefusingScope $scope,
): ?Throwable {
    $queries = [];
    $container = new Container();
    $container->instance(BeRefusingScope::class, $scope);
    bindEntityRepository($container, BeShowRepository::class, $rows, $queries);
    $parameter = new ReflectionParameter([$controller, 'action'], 0);
    $attribute = $parameter->getAttributes(BindEntity::class)[0]->newInstance();

    try {
        $attribute->resolve(
            $parameter,
            ['show' => $value],
            new Request(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => "/shows/$value"]),
            $container,
        );
    } catch (Throwable $throwable) {
        return $throwable;
    }

    return null;
}

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class BeParentTypeController
{
    public function action(
        #[BindEntity(BeShowRepository::class)] Entity $show,
    ): Response {
        return new Response('OK');
    }
}

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class BeUnionPropertyController
{
    public function action(
        #[BindEntity(BeShowRepository::class, by: 'reference')] BeShow $show,
    ): Response {
        return new Response('OK');
    }
}

/**
 * Call validate() of the attribute on the first parameter of `$controller::action()`, on a route of `$path`.
 *
 * @param class-string $controller
 */
function validateBindEntity(
    string $controller,
    string $path = '/shows/{show}',
): ?Throwable {
    $parameter = new ReflectionParameter([$controller, 'action'], 0);
    $route = new RouteDefinition(method: 'GET', path: $path, controller: $controller, action: 'action');

    try {
        $parameter->getAttributes(BindEntity::class)[0]->newInstance()->validate($parameter, $route);
    } catch (Throwable $throwable) {
        return $throwable;
    }

    return null;
}

/**
 * Call validate() of the attribute on the first parameter of `$action`, on a route of `$path`.
 */
function validateBindEntityParameter(
    Closure $action,
    string $path = '/shows/{show}',
): ?Throwable {
    $parameter = new ReflectionParameter($action, 0);
    $route = new RouteDefinition(method: 'GET', path: $path, controller: 'App\\ShowController', action: 'show');

    try {
        $parameter->getAttributes(BindEntity::class)[0]->newInstance()->validate($parameter, $route);
    } catch (Throwable $throwable) {
        return $throwable;
    }

    return null;
}

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class BeOtherEntityController
{
    public function action(
        #[BindEntity(BeSmallShowRepository::class)] BeShow $show,
    ): Response {
        return new Response('OK');
    }
}

function thrownByBindEntity(
    Closure $run,
): ?Throwable {
    try {
        $run();
    } catch (Throwable $throwable) {
        return $throwable;
    }

    return null;
}

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class BeNullableController
{
    public mixed $received = 'not called';

    public function action(
        #[BindEntity(BeShowRepository::class)] ?BeShow $show = null,
    ): Response {
        $this->received = $show;

        return new Response('OK');
    }
}

/**
 * @param array<array<string, mixed>> $rows Rows to return for every query() call
 * @param array<array{sql: string, bindings: array<mixed>}> $queries Reference to the external capture array
 */
function makeBindEntityConnection(
    array $rows,
    array &$queries,
): ConnectionInterface {
    return new class ($rows, $queries) implements ConnectionInterface
    {
        public function __construct(
            private readonly array $rows,
            /** @noinspection PhpPropertyOnlyWrittenInspection - Reference property modifies external variable */
            private array &$queries,
        ) {}

        public function connect(): void {}

        public function disconnect(): void {}

        public function isConnected(): bool
        {
            return true;
        }

        public function query(
            string $sql,
            array $bindings = [],
        ): array {
            $this->queries[] = ['sql' => $sql, 'bindings' => $bindings];

            return $this->rows;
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
            throw new RuntimeException('Not implemented');
        }

        public function lastInsertId(): int
        {
            return 0;
        }

        public function driverName(): string
        {
            return 'sqlite';
        }

        public function supportsReturning(): bool
        {
            return false;
        }

        public function quoteIdentifier(
            string $identifier,
        ): string {
            return '"' . str_replace('"', '""', $identifier) . '"';
        }
    };
}

/**
 * Put a repository into the container, built on a connection that answers every query with `$rows`.
 *
 * @param class-string<Repository> $repository
 * @param array<array<string, mixed>> $rows
 * @param array<array{sql: string, bindings: array<mixed>}> $queries
 */
function bindEntityRepository(
    Container $container,
    string $repository,
    array $rows,
    array &$queries,
): void {
    $container->instance($repository, new $repository(
        makeBindEntityConnection($rows, $queries),
        new EntityMetadataFactory(),
        new EntityHydrator(),
    ));
}

/**
 * Dispatch GET `$uri` to `$controller->action()` through a real Router. Repositories in the container
 * are built on a connection that answers every query with `$rows` and records it in `$queries`.
 *
 * @param array<array<string, mixed>> $rows
 * @param array<array{sql: string, bindings: array<mixed>}> $queries
 * @param class-string<Repository> $repository
 */
function dispatchBindEntity(
    object $controller,
    array $rows,
    array &$queries,
    string $repository = BeShowRepository::class,
    string $path = '/shows/{show}',
    string $uri = '/shows/42',
    Container $container = new Container(),
): Response {
    $routes = new RouteCollection();
    $routes->add(new RouteDefinition(
        method: 'GET',
        path: $path,
        controller: $controller::class,
        action: 'action',
    ));

    $container->instance($controller::class, $controller);
    bindEntityRepository($container, $repository, $rows, $queries);

    return new Router(matcher: new RouteMatcher($routes), container: $container)->handle(new Request(
        server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $uri, 'HTTP_ACCEPT' => 'application/json'],
    ));
}

describe('BindEntity', function (): void {
    it('gives the action the entity with the primary key from the route', function (): void {
        $queries = [];
        $controller = new BePrimaryKeyController();

        $response = dispatchBindEntity($controller, [['id' => 42, 'slug' => 'the-show']], $queries);

        expect($response->statusCode())->toBe(200)
            ->and($controller->received)->toBeInstanceOf(BeShow::class)
            ->and($controller->received->slug)->toBe('the-show')
            ->and($queries)->toHaveCount(1)
            ->and($queries[0]['bindings'])->toBe([42]);
    });

    it('looks the entity up by another property', function (
        object $controller,
        string $path,
        string $uri,
        string $where,
        string|int $binding,
    ): void {
        $queries = [];

        $response = dispatchBindEntity(
            $controller,
            [['id' => 3, 'slug' => 'the-show']],
            $queries,
            path: $path,
            uri: $uri,
        );

        expect($response->statusCode())->toBe(200)
            ->and($controller->received)->toBeInstanceOf(BeShow::class)
            ->and($queries)->toHaveCount(1)
            ->and($queries[0]['sql'])->toContain($where)
            ->and($queries[0]['bindings'])->toBe([$binding]);
    })->with([
        'by uuid, from a param of another name on a route with two parameters' => [
            new BeUuidController(),
            '/categories/{category}/shows/{token}',
            '/categories/drama/shows/0b8f6f1e-3c1a-4d0e-9a53-2f6d1b7c9e11',
            '"uuid" = ?',
            '0b8f6f1e-3c1a-4d0e-9a53-2f6d1b7c9e11',
        ],
        'a string property keeps its leading zeros' => [
            new BeSlugController(),
            '/shows/{show}',
            '/shows/007',
            '"slug" = ?',
            '007',
        ],
        'a property with another column name' => [
            new BeTitleController(),
            '/shows/{show}',
            '/shows/Dark',
            '"show_title" = ?',
            'Dark',
        ],
    ]);

    it('answers 404 for an entity that does not exist', function (
        object $controller,
        string $uri,
    ): void {
        $queries = [];

        $response = dispatchBindEntity($controller, [], $queries, uri: $uri);

        expect($response->statusCode())->toBe(404)
            ->and($response->body())->toContain('Not found.')
            ->and($controller->received)->toBe('not called')
            ->and($queries)->toHaveCount(1);
    })->with([
        'the primary key' => [new BePrimaryKeyController(), '/shows/42'],
        'another property' => [new BeSlugController(), '/shows/missing'],
        'a nullable parameter' => [new BeNullableController(), '/shows/42'],
    ]);

    it('answers 404 without a query for a value the column cannot hold', function (
        object $controller,
        string $repository,
        string $uri,
    ): void {
        $queries = [];

        $response = dispatchBindEntity(
            $controller,
            [['id' => 5, 'slug' => 'five']],
            $queries,
            repository: $repository,
            uri: $uri,
        );

        expect($response->statusCode())->toBe(404)
            ->and($response->body())->toContain('Not found.')
            ->and($controller->received)->toBe('not called')
            ->and($queries)->toBeEmpty();
    })->with([
        'letters for an int key' => [new BePrimaryKeyController(), BeShowRepository::class, '/shows/abc'],
        'digits and letters for an int key' => [new BePrimaryKeyController(), BeShowRepository::class, '/shows/5abc'],
        'a number above the integer range' => [new BePrimaryKeyController(), BeShowRepository::class, '/shows/2147483648'],
        'letters after digits for a string property on a bigint column' => [new BeCodeController(), BeShowRepository::class, '/shows/5abc'],
        'letters for an int property' => [new BeViewsController(), BeShowRepository::class, '/shows/abc'],
        'a malformed uuid' => [new BeShowUuidController(), BeShowRepository::class, '/shows/not-a-uuid'],
        'a uuid followed by a newline' => [new BeShowUuidController(), BeShowRepository::class, '/shows/0b8f6f1e-3c1a-4d0e-9a53-2f6d1b7c9e11%0A'],
        'invalid UTF-8 for a string property' => [new BeSlugController(), BeShowRepository::class, '/shows/%FF'],
        'invalid UTF-8 for a char(26) property' => [new BeUlidController(), BeShowRepository::class, '/shows/%FF'],
        'a number above the smallint range' => [new BeSmallController(), BeSmallShowRepository::class, '/shows/32768'],
    ]);

    it('finds a bigint key above the integer range', function (): void {
        $queries = [];
        $controller = new BeBigController();

        $response = dispatchBindEntity(
            $controller,
            [['id' => 2147483648]],
            $queries,
            repository: BeBigShowRepository::class,
            uri: '/shows/2147483648',
        );

        expect($response->statusCode())->toBe(200)
            ->and($controller->received)->toBeInstanceOf(BeBigShow::class)
            ->and($queries)->toHaveCount(1)
            ->and($queries[0]['bindings'])->toBe([2147483648]);
    });

    it('gives the action an entity its scope allows', function (): void {
        $queries = [];
        $controller = new BeScopedController();
        $scope = new BeRecordingScope();
        $container = new Container();
        $container->instance(BeRecordingScope::class, $scope);

        $response = dispatchBindEntity(
            $controller,
            [['id' => 42, 'slug' => 'the-show']],
            $queries,
            container: $container,
        );

        expect($response->statusCode())->toBe(200)
            ->and($controller->received)->toBeInstanceOf(BeShow::class)
            ->and($scope->asked)->toBe($controller->received)
            ->and($scope->request?->path())->toBe('/shows/42');
    });

    it('answers a refused scope exactly like a missing entity', function (
        string $controller,
        string $value,
    ): void {
        $queries = [];
        $row = [['id' => 42, 'slug' => '42']];
        $refusing = new BeRefusingScope();
        $refusedContainer = new Container();
        $refusedContainer->instance(BeRefusingScope::class, $refusing);
        $refusedController = new $controller();
        $missingScope = new BeRefusingScope();
        $missingContainer = new Container();
        $missingContainer->instance(BeRefusingScope::class, $missingScope);

        $refused = dispatchBindEntity(
            $refusedController,
            $row,
            $queries,
            uri: "/shows/$value",
            container: $refusedContainer,
        );
        $missing = dispatchBindEntity(
            new $controller(),
            [],
            $queries,
            uri: "/shows/$value",
            container: $missingContainer,
        );
        $refusedException = resolveBindEntityDirectly($controller, $row, $value, new BeRefusingScope());
        $missingException = resolveBindEntityDirectly($controller, [], $value, new BeRefusingScope());

        expect($refused->statusCode())->toBe(404)
            ->and($refused->statusCode())->toBe($missing->statusCode())
            ->and($refused->headers())->toBe($missing->headers())
            ->and($refused->body())->toBe($missing->body())
            ->and($refusedController->received)->toBe('not called')
            ->and($refusing->asked)->toBe(1)
            ->and($missingScope->asked)->toBe(0)
            ->and($refusedException)->toBeInstanceOf(EntityNotFoundException::class)
            ->and($refusedException::class)->toBe($missingException::class)
            ->and($refusedException->getMessage())->toBe($missingException->getMessage())
            ->and($refusedException->getContext())->toBe($missingException->getContext())
            ->and($refusedException->getSuggestion())->toBe($missingException->getSuggestion())
            ->and($refusedException->entityClass)->toBe($missingException->entityClass)
            ->and($refusedException->id)->toBe($missingException->id);
    })->with([
        'the primary key' => [BeRefusedController::class, '42'],
        'another property' => [BeRefusedByController::class, '42'],
    ]);

    it('accepts a valid configuration when routes are discovered', function (
        string $controller,
    ): void {
        expect(validateBindEntity($controller))->toBeNull();
    })->with([
        'the entity class' => [BePrimaryKeyController::class],
        'a parent type of the entity' => [BeParentTypeController::class],
        'a nullable parameter' => [BeNullableController::class],
        'an int|string property with a column type' => [BeUnionPropertyController::class],
    ]);

    it('rejects a wrong configuration when routes are discovered', function (
        Closure $action,
        string $path,
        string $reason,
    ): void {
        $exception = validateBindEntityParameter($action, $path);

        expect($exception)->toBeInstanceOf(RouteException::class)
            ->and($exception->getMessage())->toBe(
                '#[' . BindEntity::class . "] cannot be used on controller parameter 'show': $reason",
            )
            ->and($exception->getContext())->toContain("GET $path", 'App\\ShowController::show()')
            ->and($exception->getSuggestion())->not->toBeEmpty();
    })->with([
        'an unknown route parameter' => [
            fn (#[BindEntity(BeShowRepository::class)] BeShow $show) => null,
            '/shows/{id}',
            "the route has no parameter 'show'",
        ],
        'a repository class that does not exist' => [
            fn (#[BindEntity('App\Missing\ShowRepository')] BeShow $show) => null,
            '/shows/{show}',
            "the repository class 'App\Missing\ShowRepository' does not exist",
        ],
        'a repository interface' => [
            fn (#[BindEntity(BeShowRepositoryInterface::class)] BeShow $show) => null,
            '/shows/{show}',
            "'Marko\Database\Tests\Attributes\BeShowRepositoryInterface' is an interface, which has no ENTITY_CLASS",
        ],
        'an abstract repository class' => [
            fn (#[BindEntity(BeAbstractShowRepository::class)] BeShow $show) => null,
            '/shows/{show}',
            "'Marko\Database\Tests\Attributes\BeAbstractShowRepository' is abstract, so it cannot be built",
        ],
        'a class that is no repository' => [
            fn (#[BindEntity(BeShow::class)] BeShow $show) => null,
            '/shows/{show}',
            "'Marko\Database\Tests\Attributes\BeShow' does not extend Marko\Database\Repository\Repository",
        ],
        'a repository without an ENTITY_CLASS' => [
            fn (#[BindEntity(BeNoEntityRepository::class)] BeShow $show) => null,
            '/shows/{show}',
            "'Marko\Database\Tests\Attributes\BeNoEntityRepository' has no ENTITY_CLASS",
        ],
        'a repository whose ENTITY_CLASS is no entity' => [
            fn (#[BindEntity(BeNotEntityRepository::class)] BeShow $show) => null,
            '/shows/{show}',
            "ENTITY_CLASS 'stdClass' of 'Marko\Database\Tests\Attributes\BeNotEntityRepository' does not extend Marko\Database\Entity\Entity",
        ],
        'another entity than the repository manages' => [
            fn (#[BindEntity(BeSmallShowRepository::class)] BeShow $show) => null,
            '/shows/{show}',
            "its type 'Marko\Database\Tests\Attributes\BeShow' is not the entity class 'Marko\Database\Tests\Attributes\BeSmallShow' of 'Marko\Database\Tests\Attributes\BeSmallShowRepository' or a parent of it",
        ],
        'a parameter without a type' => [
            fn (#[BindEntity(BeShowRepository::class)] $show) => null,
            '/shows/{show}',
            'it has no type, so it does not name one entity class',
        ],
        'a union type' => [
            fn (#[BindEntity(BeShowRepository::class)] BeShow|BeSmallShow $show) => null,
            '/shows/{show}',
            "its type 'Marko\Database\Tests\Attributes\BeShow|Marko\Database\Tests\Attributes\BeSmallShow' is a union or intersection, so it does not name one entity class",
        ],
        'a property the entity does not have' => [
            fn (#[BindEntity(BeShowRepository::class, by: 'nope')] BeShow $show) => null,
            '/shows/{show}',
            "the entity 'Marko\Database\Tests\Attributes\BeShow' has no property 'nope'",
        ],
        'a property that is not public' => [
            fn (#[BindEntity(BeOddShowRepository::class, by: 'hidden')] BeOddShow $show) => null,
            '/shows/{show}',
            "the property 'hidden' of 'Marko\Database\Tests\Attributes\BeOddShow' is not public, and only public properties are mapped to columns",
        ],
        'a property without a column' => [
            fn (#[BindEntity(BeOddShowRepository::class, by: 'plain')] BeOddShow $show) => null,
            '/shows/{show}',
            "the property 'plain' of 'Marko\Database\Tests\Attributes\BeOddShow' has no #[Column]",
        ],
        'an entity without a primary key' => [
            fn (#[BindEntity(BeOddShowRepository::class)] BeOddShow $show) => null,
            '/shows/{show}',
            "the entity 'Marko\Database\Tests\Attributes\BeOddShow' has no public property with #[Column(primaryKey: true)]",
        ],
        'a property with a cast' => [
            fn (#[BindEntity(BeTypedShowRepository::class, by: 'casted')] BeTypedShow $show) => null,
            '/shows/{show}',
            "the property 'casted' of 'Marko\Database\Tests\Attributes\BeTypedShow' has a #[Cast], which expects the PHP value and not the text of a URL",
        ],
        'an encrypted property' => [
            fn (#[BindEntity(BeTypedShowRepository::class, by: 'secret')] BeTypedShow $show) => null,
            '/shows/{show}',
            "the property 'secret' of 'Marko\Database\Tests\Attributes\BeTypedShow' is #[Encrypted], so the database holds a different value than the URL",
        ],
        'an enum property' => [
            fn (#[BindEntity(BeTypedShowRepository::class, by: 'status')] BeTypedShow $show) => null,
            '/shows/{show}',
            "the property 'status' of 'Marko\Database\Tests\Attributes\BeTypedShow' has the type 'Marko\Database\Tests\Attributes\BeStatus', and only int, string or a union of them can be bound",
        ],
        'a property without a type' => [
            fn (#[BindEntity(BeTypedShowRepository::class, by: 'loose')] BeTypedShow $show) => null,
            '/shows/{show}',
            "the property 'loose' of 'Marko\Database\Tests\Attributes\BeTypedShow' has no type, and only int, string or a union of them can be bound",
        ],
        'a string property on a timestamp column' => [
            fn (#[BindEntity(BeTypedShowRepository::class, by: 'airedAt')] BeTypedShow $show) => null,
            '/shows/{show}',
            "the property 'airedAt' of 'Marko\Database\Tests\Attributes\BeTypedShow' has the column type 'timestamp', which cannot be bound from a URL value",
        ],
        'a union property without a column type' => [
            fn (#[BindEntity(BeTypedShowRepository::class, by: 'either')] BeTypedShow $show) => null,
            '/shows/{show}',
            "the property 'either' of 'Marko\Database\Tests\Attributes\BeTypedShow' has a union type and no #[Column(type:)], so its column type is not known",
        ],
        'an int property on a text column' => [
            fn (#[BindEntity(BeTypedShowRepository::class, by: 'count')] BeTypedShow $show) => null,
            '/shows/{show}',
            "the property 'count' of 'Marko\Database\Tests\Attributes\BeTypedShow' is an int on the column type 'varchar', and an int needs an integer column type",
        ],
        'a scope that is no scope' => [
            fn (#[BindEntity(BeShowRepository::class, scope: stdClass::class)] BeShow $show) => null,
            '/shows/{show}',
            "the scope 'stdClass' does not implement Marko\Database\Routing\RouteBindingScopeInterface",
        ],
    ]);

    it('rejects a wrong configuration at dispatch', function (
        object $controller,
        string $repository,
        string $path,
        string $reason,
    ): void {
        $queries = [];

        $exception = null;

        try {
            dispatchBindEntity(
                $controller,
                [['id' => 42, 'slug' => 'the-show']],
                $queries,
                repository: $repository,
                path: $path,
            );
        } catch (Throwable $throwable) {
            $exception = $throwable;
        }

        expect($exception)->toBeInstanceOf(RouteException::class)
            ->and($exception->getMessage())->toContain($reason)
            ->and($queries)->toBeEmpty();
    })->with([
        'a repository of another entity' => [
            new BeOtherEntityController(),
            BeSmallShowRepository::class,
            '/shows/{show}',
            "is not the entity class 'Marko\Database\Tests\Attributes\BeSmallShow'",
        ],
        'a route parameter that does not exist' => [
            new BePrimaryKeyController(),
            BeShowRepository::class,
            '/shows/{id}',
            "the route has no parameter 'show'",
        ],
    ]);

    it('fails route collection for a repository of another entity', function (): void {
        $manifest = new ModuleManifest(
            name: 'test/bind-entity',
            version: '1.0.0',
            path: __DIR__ . '/Fixtures/OtherEntity',
        );
        $collector = new RouteCollector(new PreferenceRegistry(), new ClassFileParser());

        $exception = thrownByBindEntity(fn () => $collector->collect([$manifest]));

        expect($exception)->toBeInstanceOf(RouteException::class)
            ->and($exception->getMessage())->toContain(
                "is not the entity class 'Marko\\Database\\Tests\\Attributes\\BeSmallShow'",
            )
            ->and($exception->getContext())->toContain('GET /shows/{show}', 'OtherEntityController::action()');
    });
});
