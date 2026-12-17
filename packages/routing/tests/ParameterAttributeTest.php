<?php

declare(strict_types=1);

namespace Marko\Routing\Tests\ParameterAttribute;

use Attribute;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Discovery\ClassFileParser;
use Marko\Core\Module\ModuleManifest;
use Marko\Routing\Attributes\FromQuery;
use Marko\Routing\Attributes\ResolvesParameterInterface;
use Marko\Routing\Exceptions\RouteException;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Routing\RouteCollection;
use Marko\Routing\RouteCollector;
use Marko\Routing\RouteDefinition;
use Marko\Routing\RouteMatcher;
use Marko\Routing\Router;
use ReflectionParameter;
use Throwable;

/**
 * What the router handed to an attribute's resolve().
 */
readonly class ReceivedByAttribute
{
    /**
     * @param array<string, mixed> $routeParameters
     */
    public function __construct(
        public ReflectionParameter $parameter,
        public array $routeParameters,
        public Request $request,
        public ContainerInterface $container,
    ) {}
}

#[Attribute(Attribute::TARGET_PARAMETER)]
readonly class ReturnsReceived implements ResolvesParameterInterface
{
    public function validate(
        ReflectionParameter $parameter,
        RouteDefinition $route,
    ): void {}

    public function resolve(
        ReflectionParameter $parameter,
        array $routeParameters,
        Request $request,
        ContainerInterface $container,
    ): ReceivedByAttribute {
        return new ReceivedByAttribute($parameter, $routeParameters, $request, $container);
    }
}

#[Attribute(Attribute::TARGET_PARAMETER)]
readonly class ReturnsNull implements ResolvesParameterInterface
{
    public function validate(
        ReflectionParameter $parameter,
        RouteDefinition $route,
    ): void {}

    public function resolve(
        ReflectionParameter $parameter,
        array $routeParameters,
        Request $request,
        ContainerInterface $container,
    ): null {
        return null;
    }
}

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class ReceivedController
{
    public mixed $received = 'not called';

    public function action(
        #[ReturnsReceived] ReceivedByAttribute $thing,
    ): Response {
        $this->received = $thing;

        return new Response('OK');
    }
}

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class NullController
{
    public mixed $received = 'not called';

    public function action(
        #[ReturnsNull] ?string $name = 'fallback',
    ): Response {
        $this->received = $name;

        return new Response('OK');
    }
}

readonly class Post {}

#[Attribute(Attribute::TARGET_PARAMETER)]
readonly class RejectsParameter implements ResolvesParameterInterface
{
    public function validate(
        ReflectionParameter $parameter,
        RouteDefinition $route,
    ): void {
        throw RouteException::invalidParameterAttribute(
            parameter: $parameter,
            attribute: self::class,
            reason: 'it rejects every parameter',
            suggestion: 'Remove the attribute',
            route: $route,
        );
    }

    public function resolve(
        ReflectionParameter $parameter,
        array $routeParameters,
        Request $request,
        ContainerInterface $container,
    ): null {
        return null;
    }
}

#[Attribute(Attribute::TARGET_PARAMETER)]
readonly class ResolvesPost implements ResolvesParameterInterface
{
    public function validate(
        ReflectionParameter $parameter,
        RouteDefinition $route,
    ): void {}

    public function resolve(
        ReflectionParameter $parameter,
        array $routeParameters,
        Request $request,
        ContainerInterface $container,
    ): Post {
        return new Post();
    }
}

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class PostController
{
    public mixed $received = 'not called';

    public function action(
        #[ResolvesPost] Post $post,
    ): Response {
        $this->received = $post;

        return new Response('OK');
    }
}

/**
 * Dispatch GET `$uri` to `$controller->action()`, routed on `$path`.
 */
function dispatchParameterAttribute(
    object $controller,
    Container $container = new Container(),
    string $path = '/items/{id}',
    string $uri = '/items/42',
): Response {
    $routes = new RouteCollection();
    $routes->add(new RouteDefinition(
        method: 'GET',
        path: $path,
        controller: $controller::class,
        action: 'action',
    ));

    $container->instance($controller::class, $controller);

    return new Router(matcher: new RouteMatcher($routes), container: $container)->handle(new Request(
        server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $uri, 'HTTP_ACCEPT' => 'application/json'],
    ));
}

/**
 * Load the fixture controller `$class` of the fixture module `$module` and return its name.
 *
 * @return class-string
 */
function parameterAttributeFixture(
    string $module,
    string $class,
): string {
    require_once __DIR__ . "/Fixtures/ParameterAttributes/$module/src/$class.php";

    return "Test\\ParameterAttributes\\$class";
}

/**
 * Collect the routes of the fixture module `$module`, as route discovery does.
 *
 * @param array<class-string, class-string> $replacements parent => child, as #[Preference] registers them
 */
function collectParameterAttributeRoutes(
    string $module,
    array $replacements = [],
): RouteCollection {
    $manifest = new ModuleManifest(
        name: 'test/parameter-attributes',
        version: '1.0.0',
        path: __DIR__ . "/Fixtures/ParameterAttributes/$module",
    );
    $registry = new PreferenceRegistry();

    // A subclass is loaded after the class it extends
    $files = glob("$manifest->path/src/*.php");
    sort($files);

    foreach ($files as $file) {
        require_once $file;
    }

    foreach ($replacements as $parent => $child) {
        $registry->register($parent, $child);
    }

    return new RouteCollector($registry, new ClassFileParser())->collect([$manifest]);
}

function thrownBy(
    callable $run,
): ?Throwable {
    try {
        $run();
    } catch (Throwable $throwable) {
        return $throwable;
    }

    return null;
}

describe('parameter attributes', function (): void {
    it('gives a param the value its attribute resolves', function (
        object $controller,
        callable $assertReceived,
    ): void {
        $container = new Container();

        dispatchParameterAttribute($controller, $container);

        $assertReceived($controller->received, $container);
    })->with([
        'the parameter, route parameters, request and container' => [
            new ReceivedController(),
            function (
                ReceivedByAttribute $received,
                Container $container,
            ): void {
                expect($received->parameter->getName())->toBe('thing')
                    ->and($received->routeParameters)->toBe(['id' => '42'])
                    ->and($received->request->path())->toBe('/items/42')
                    ->and($received->container)->toBe($container);
            },
        ],
        'null on a nullable parameter with a non-null default' => [
            new NullController(),
            function (
                mixed $received,
            ): void {
                expect($received)->toBeNull();
            },
        ],
    ]);

    it('asks the attribute before the route param of the same name', function (): void {
        $controller = new PostController();

        $response = dispatchParameterAttribute($controller, path: '/posts/{post}', uri: '/posts/7');

        expect($response->statusCode())->toBe(200)
            ->and($controller->received)->toBeInstanceOf(Post::class);
    });

    it('rejects a param with two attributes that supply its value', function (
        string $module,
        string $class,
        array $attributes,
    ): void {
        $controller = parameterAttributeFixture($module, $class);

        foreach ([
            'dispatch' => fn () => dispatchParameterAttribute(new $controller()),
            'collect' => fn () => collectParameterAttributeRoutes($module),
        ] as $run) {
            $exception = thrownBy($run);

            expect($exception)->toBeInstanceOf(RouteException::class)
                ->and($exception->getMessage())->toContain("'post'", ...$attributes)
                ->and($exception->getContext())->toContain("$controller::action()");
        }
    })->with([
        'two resolver attributes' => ['TwoResolvers', 'TwoResolversController', [ReturnsNull::class, ResolvesPost::class]],
        'a resolver plus FromQuery' => ['ResolverAndQuery', 'ResolverAndQueryController', [ResolvesPost::class, FromQuery::class]],
    ]);

    it('validates param attributes when routes are collected', function (
        string $module,
        array $replacements,
        ?string $failingController,
    ): void {
        $exception = thrownBy(fn () => collectParameterAttributeRoutes($module, $replacements));

        if ($failingController === null) {
            expect($exception)->toBeNull();

            return;
        }

        expect($exception)->toBeInstanceOf(RouteException::class)
            ->and($exception->getMessage())->toBe(
                '#[' . RejectsParameter::class . "] cannot be used on controller parameter 'post': it rejects every parameter",
            )
            ->and($exception->getContext())->toContain('GET /items/{id}', "$failingController::action()")
            ->and($exception->getSuggestion())->toBe('Remove the attribute');
    })->with([
        'a plain controller' => [
            'InvalidPlain',
            [],
            'Test\ParameterAttributes\InvalidPlain\PlainController',
        ],
        'a preference that repeats the attribute' => [
            'InvalidRepeated',
            ['Test\ParameterAttributes\InvalidRepeated\BaseController' => 'Test\ParameterAttributes\InvalidRepeated\ChildController'],
            'Test\ParameterAttributes\InvalidRepeated\ChildController',
        ],
        'a preference that replaces the action without the attribute' => [
            'InvalidDropped',
            ['Test\ParameterAttributes\InvalidDropped\BaseController' => 'Test\ParameterAttributes\InvalidDropped\ChildController'],
            null,
        ],
    ]);

    it('rejects an unknown attribute class on a param of a routed action', function (
        string $module,
        string $controller,
        ?string $missingClass,
    ): void {
        $exception = thrownBy(fn () => collectParameterAttributeRoutes($module));

        if ($missingClass === null) {
            expect($exception)->toBeNull();

            return;
        }

        expect($exception)->toBeInstanceOf(RouteException::class)
            ->and($exception->getMessage())->toBe(
                "Attribute class '$missingClass' not found on controller '$controller'",
            );
    })->with([
        'an app class' => [
            'UnknownApp',
            'Test\ParameterAttributes\UnknownApp\UnknownAppController',
            'Test\ParameterAttributes\UnknownApp\MissingAttribute',
        ],
        'a class of a Marko package that is not installed' => [
            'UnknownMarko',
            'Test\ParameterAttributes\UnknownMarko\UnknownMarkoController',
            'Marko\NotInstalled\Attributes\MissingAttribute',
        ],
        'a param of a method without a route' => [
            'UnroutedMethod',
            'Test\ParameterAttributes\UnroutedMethod\UnroutedMethodController',
            null,
        ],
    ]);
});
