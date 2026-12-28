<?php

declare(strict_types=1);

namespace Marko\Routing;

use Marko\Config\Exceptions\ConfigException;
use Marko\Core\Attributes\Preference;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Discovery\ClassFileParser;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Module\ModuleManifest;
use Marko\Routing\Attributes\ResolvesParameterInterface;
use Marko\Routing\Attributes\Route;
use Marko\Routing\Exceptions\RouteConflictException;
use Marko\Routing\Exceptions\RouteException;
use Psr\Container\ContainerExceptionInterface;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use ReflectionParameter;

/**
 * Live route discovery: scans every module's src/ directory for controllers
 * and collects their routes, honouring #[Preference] inheritance.
 *
 * Used by RoutingBootstrapper on a live boot and by RouteCacheContributor
 * when compiling the discovery cache, so both produce the same routes in
 * the same registration order.
 */
readonly class RouteCollector
{
    private RouteDiscovery $discovery;

    private PreferenceRouteResolver $resolver;

    private MethodAttributeChecker $methodAttributeChecker;

    public function __construct(
        private PreferenceRegistry $preferenceRegistry,
        private ClassFileParser $classFileParser,
        ?ContainerInterface $container = null,
        private RouteAttributeReader $attributeReader = new RouteAttributeReader(),
    ) {
        $this->discovery = new RouteDiscovery($container);
        $this->resolver = new PreferenceRouteResolver($this->preferenceRegistry, $this->discovery);
        $this->methodAttributeChecker = new MethodAttributeChecker($this->attributeReader, $this->classFileParser);
    }

    /**
     * Collect the routes of every module, in module load order.
     *
     * @param array<ModuleManifest> $modules
     * @throws RouteException|RouteConflictException|ReflectionException|ModuleException|ConfigException|ContainerExceptionInterface
     */
    public function collect(
        array $modules,
    ): RouteCollection {
        $routes = new RouteCollection();

        /** @var array<string, bool> $processedControllers */
        $processedControllers = [];

        /** @var list<class-string> $otherClasses */
        $otherClasses = [];

        /** @var list<class-string> $routeAttributes */
        $routeAttributes = [];

        foreach ($modules as $module) {
            ['controllers' => $controllers, 'others' => $others] = $this->findControllerClasses($module);
            $otherClasses = [...$otherClasses, ...$others];
            $routeAttributes = [
                ...$routeAttributes,
                ...array_filter($others, fn (string $class): bool => is_subclass_of($class, Route::class)),
            ];

            foreach ($controllers as $className) {
                // Skip if this controller's parent has a Preference that replaces it
                // (we'll process the Preference class instead)
                if ($this->preferenceRegistry->getPreference($className) !== null) {
                    continue;
                }

                // Skip if already processed (e.g., as a Preference)
                if (isset($processedControllers[$className])) {
                    continue;
                }

                $processedControllers[$className] = true;

                // Resolve routes considering Preference inheritance
                foreach ($this->resolver->resolveRoutes($className) as $route) {
                    $this->checkParameterAttributes($route);
                    $routes->add($route);
                }
            }
        }

        $this->methodAttributeChecker->check($modules, $otherClasses, $routeAttributes);

        return $routes;
    }

    /**
     * Check the attributes on the parameters of a final route's action.
     *
     * @throws RouteException|ReflectionException
     */
    private function checkParameterAttributes(
        RouteDefinition $route,
    ): void {
        $method = new ReflectionMethod($route->controller, $route->action);

        foreach ($method->getParameters() as $parameter) {
            $this->attributeReader->assertParameterAttributesExist($parameter, $route->controller);
            $resolver = $this->attributeReader->parameterResolver($parameter, $route->controller, $route->action);

            if ($resolver === null) {
                $this->assertResolverNotDropped($method, $parameter, $route);

                continue;
            }

            $resolver->validate($parameter, $route);
        }
    }

    /**
     * PHP does not inherit parameter attributes: a parameter without a resolver attribute must not
     * have one on the same parameter of the action it overrides.
     *
     * @throws RouteException|ReflectionException
     */
    private function assertResolverNotDropped(
        ReflectionMethod $method,
        ReflectionParameter $parameter,
        RouteDefinition $route,
    ): void {
        $parentClass = $method->getDeclaringClass()->getParentClass();

        while (
            $parentClass !== false
            && $parentClass->hasMethod($method->getName())
        ) {
            $parentMethod = $parentClass->getMethod($method->getName());
            $parentParameter = $parentMethod->getParameters()[$parameter->getPosition()] ?? null;
            $attributes = ($parentParameter === null || $parentMethod->isPrivate())
                ? []
                : $this->attributeReader->matching($parentParameter, ResolvesParameterInterface::class);

            if ($attributes !== []) {
                throw RouteException::droppedParameterAttribute(
                    parameter: $parameter,
                    attribute: $attributes[0]->getName(),
                    parentClass: $parentMethod->getDeclaringClass()->getName(),
                    route: $route,
                );
            }

            $parentClass = $parentMethod->getDeclaringClass()->getParentClass();
        }
    }

    /**
     * Find controller classes in a module's src directory, and the other classes it loaded.
     *
     * @return array{controllers: list<class-string>, others: list<class-string>}
     * @throws ReflectionException|ModuleException
     */
    private function findControllerClasses(
        ModuleManifest $module,
    ): array {
        $srcPath = $module->path . '/src';
        if (!is_dir($srcPath)) {
            return ['controllers' => [], 'others' => []];
        }

        $classes = ['controllers' => [], 'others' => []];

        foreach ($this->classFileParser->findPhpFilesWithAttributes($srcPath) as $file) {
            $filePath = $file->getPathname();
            $className = $this->classFileParser->extractClassName($filePath);

            if ($className === null) {
                continue;
            }

            // Ensure the class file is loaded
            if (!$this->classFileParser->loadClass($filePath, $className)) {
                continue;
            }

            // Check if the class has any route attributes (including from parent)
            // or if it's a Preference that replaces a controller with routes
            $kind = $this->isRoutableController($className) ? 'controllers' : 'others';
            $classes[$kind][] = $className;
        }

        return $classes;
    }

    /**
     * A class is routable if it has route attributes on its methods, or it is a
     * Preference that extends a class with route attributes.
     *
     * @throws ReflectionException
     */
    private function isRoutableController(
        string $className,
    ): bool {
        $reflection = new ReflectionClass($className);

        return $this->hasRouteAttributes($reflection)
            || $this->isPreferenceForController($reflection);
    }

    /**
     * Check if a class has any route attributes on its methods, declared or inherited.
     *
     * @param ReflectionClass<object> $reflection
     */
    private function hasRouteAttributes(
        ReflectionClass $reflection,
    ): bool {
        return array_any(
            $reflection->getMethods(),
            fn (ReflectionMethod $method): bool => $this->attributeReader->matching($method, Route::class) !== [],
        );
    }

    /**
     * Check if a class is a Preference that extends a controller with routes.
     *
     * @param ReflectionClass<object> $reflection
     * @throws ReflectionException
     */
    private function isPreferenceForController(
        ReflectionClass $reflection,
    ): bool {
        $preferenceAttributes = $reflection->getAttributes(Preference::class);
        if (empty($preferenceAttributes)) {
            return false;
        }

        $preference = $preferenceAttributes[0]->newInstance();
        $replacedClass = $preference->replaces;

        // Check if the replaced class has route attributes
        if (!class_exists($replacedClass)) {
            return false;
        }

        return $this->hasRouteAttributes(new ReflectionClass($replacedClass));
    }
}
