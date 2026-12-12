<?php

declare(strict_types=1);

namespace Marko\Routing;

use Error;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Exceptions\ConfigException;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Exceptions\MarkoException;
use Marko\Core\Module\ModuleManifest;
use Marko\Routing\Attributes\DisableRoute;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Attributes\Route;
use Marko\Routing\Attributes\RoutePrefix;
use Marko\Routing\Attributes\WithoutMiddleware;
use Marko\Routing\Exceptions\RouteException;
use Psr\Container\ContainerExceptionInterface;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use Uri\InvalidUriException;

class RouteDiscovery
{
    public function __construct(
        private readonly ?ContainerInterface $container = null,
    ) {}

    /**
     * Discover routes in a module's src directory.
     *
     * @return array<RouteDefinition>
     */
    public function discoverInModule(
        ModuleManifest $manifest,
    ): array {
        return [];
    }

    /**
     * Discover routes from a specific class.
     *
     * An action that overrides an ancestor's method keeps the method-level
     * middleware and exclusions every ancestor declares on it, root ancestor
     * first, de-duplicated.
     *
     * @param class-string $className
     * @return array<RouteDefinition>
     * @throws ReflectionException|RouteException|ConfigException|ContainerExceptionInterface
     */
    public function discoverFromClass(
        string $className,
    ): array {
        $routes = [];
        $reflection = new ReflectionClass($className);
        $classLevel = $this->classLevelMiddleware($reflection);

        foreach ($reflection->getMethods() as $method) {
            if ($this->isRouteDisabled($method)) {
                continue;
            }

            foreach ($method->getAttributes() as $attribute) {
                $instance = $this->instantiate($attribute, $className);
                if ($instance instanceof Route) {
                    $inherited = $this->ancestorMethodAttributes($method);
                    $methodMiddleware = $this->getMethodMiddleware($method);
                    $prefix = $this->resolvePrefix($method->getDeclaringClass());
                    $routes[] = new RouteDefinition(
                        method: $instance->getMethod(),
                        path: $this->joinPrefix($prefix?->prefix ?? '', $instance->path),
                        controller: $className,
                        action: $method->getName(),
                        middleware: array_values(array_unique(array_merge(
                            $classLevel['middleware'],
                            $inherited['middleware'],
                            $instance->middleware,
                            $methodMiddleware,
                        ))),
                        name: $instance->name === null ? null : ($prefix?->namePrefix ?? '') . $instance->name,
                        withoutMiddleware: array_values(array_unique(array_merge(
                            $classLevel['withoutMiddleware'],
                            $inherited['withoutMiddleware'],
                            $this->getWithoutMiddleware($method),
                        ))),
                    );
                }
            }
        }

        return $routes;
    }

    /**
     * Middleware and exclusions for an #[InheritRoute] override: the class-level
     * ones of the class and its ancestors, the method-level ones ancestors
     * declare on the action (root ancestor first), then the override's own,
     * de-duplicated. This is the same stack the class would get by re-declaring
     * the parent's route attribute.
     *
     * @param class-string $className
     * @return array{middleware: array<int, string>, withoutMiddleware: array<int, string>}
     * @throws ReflectionException|RouteException
     */
    public function inheritedActionMiddleware(
        string $className,
        string $action,
    ): array {
        $method = new ReflectionMethod($className, $action);
        $classLevel = $this->classLevelMiddleware(new ReflectionClass($className));
        $inherited = $this->ancestorMethodAttributes($method);

        return [
            'middleware' => array_values(array_unique(array_merge(
                $classLevel['middleware'],
                $inherited['middleware'],
                $this->getMethodMiddleware($method),
            ))),
            'withoutMiddleware' => array_values(array_unique(array_merge(
                $classLevel['withoutMiddleware'],
                $inherited['withoutMiddleware'],
                $this->getWithoutMiddleware($method),
            ))),
        ];
    }

    /**
     * Class-level middleware and exclusions from the class and every ancestor,
     * so a #[Preference] subclass keeps its parent's middleware and exclusions.
     *
     * @return array{middleware: array<int, string>, withoutMiddleware: array<int, string>}
     * @throws RouteException
     */
    private function classLevelMiddleware(
        ReflectionClass $reflection,
    ): array {
        $hierarchy = $this->classHierarchy($reflection);

        return [
            'middleware' => array_values(array_unique(array_merge(
                ...array_map($this->getClassMiddleware(?), $hierarchy),
            ))),
            'withoutMiddleware' => array_merge(
                ...array_map($this->getWithoutMiddleware(?), $hierarchy),
            ),
        ];
    }

    /**
     * Instantiate an attribute, or null when it belongs to an uninstalled
     * Marko package.
     *
     * @throws RouteException
     */
    private function instantiate(
        ReflectionAttribute $attribute,
        string $controller,
    ): ?object {
        try {
            return $attribute->newInstance();
        } catch (Error $e) {
            $missingClass = MarkoException::extractMissingClass($e);
            if ($missingClass === null) {
                throw $e;
            }
            if (MarkoException::inferPackageName($missingClass) !== null) {
                return null;
            }
            throw RouteException::attributeClassNotFound($controller, $missingClass, $e);
        }
    }

    /**
     * Method-level middleware and exclusions that ancestors declare on the same
     * action, root ancestor first. Starts above the class that declares the
     * method, so an override keeps what its parent put on the action.
     *
     * @return array{middleware: array<int, string>, withoutMiddleware: array<int, string>}
     * @throws RouteException
     */
    private function ancestorMethodAttributes(
        ReflectionMethod $method,
    ): array {
        $declarations = [];
        $ancestor = $method->getDeclaringClass()->getParentClass();

        while ($ancestor !== false) {
            if (
                $ancestor->hasMethod($method->getName())
                && $ancestor->getMethod($method->getName())->getDeclaringClass()->getName() === $ancestor->getName()
            ) {
                array_unshift($declarations, $ancestor->getMethod($method->getName()));
            }

            $ancestor = $ancestor->getParentClass();
        }

        $middleware = [];
        $withoutMiddleware = [];

        foreach ($declarations as $declaration) {
            $controller = $declaration->getDeclaringClass()->getName();

            foreach ($declaration->getAttributes() as $attribute) {
                $instance = $this->instantiate($attribute, $controller);
                if ($instance instanceof Route) {
                    $middleware = array_merge($middleware, $instance->middleware);
                }
            }

            foreach ($declaration->getAttributes(Middleware::class) as $attribute) {
                $middleware = array_merge($middleware, $this->instantiate($attribute, $controller)?->middleware ?? []);
            }

            foreach ($declaration->getAttributes(WithoutMiddleware::class) as $attribute) {
                $withoutMiddleware = array_merge(
                    $withoutMiddleware,
                    $this->instantiate($attribute, $controller)?->middleware ?? [],
                );
            }
        }

        return ['middleware' => $middleware, 'withoutMiddleware' => $withoutMiddleware];
    }

    /**
     * The #[RoutePrefix] for a method's declaring class, or for its nearest
     * ancestor that has one.
     *
     * @throws RouteException|ConfigException|ContainerExceptionInterface When the prefix is invalid or its config value cannot be read
     */
    private function resolvePrefix(
        ReflectionClass $class,
    ): ?RoutePrefix {
        $current = $class;

        while ($current !== false) {
            $attributes = $current->getAttributes(RoutePrefix::class);

            if ($attributes !== []) {
                $prefix = $attributes[0]->newInstance();

                if (
                    $prefix->prefix === ''
                    && $prefix->config === null
                ) {
                    throw RouteException::prefixWithoutValue($current->getName());
                }

                if (
                    $prefix->prefix !== ''
                    && !str_starts_with($prefix->prefix, '/')
                ) {
                    throw RouteException::invalidPrefix($current->getName(), $prefix->prefix);
                }

                return $prefix->config === null
                    ? $prefix
                    : $this->resolveConfiguredPrefix($current, $prefix, $prefix->config);
            }

            $current = $current->getParentClass();
        }

        return null;
    }

    /**
     * A #[RoutePrefix] whose prefix is the config value joined to the literal one.
     *
     * @throws RouteException|ConfigException|ContainerExceptionInterface
     */
    private function resolveConfiguredPrefix(
        ReflectionClass $class,
        RoutePrefix $prefix,
        string $key,
    ): RoutePrefix {
        $container = $this->container
            ?? throw RouteException::configuredPrefixWithoutContainer($class->getName(), $key);
        $value = $container->get(ConfigRepositoryInterface::class)->getString($key);

        if (!str_starts_with($value, '/')) {
            throw RouteException::configuredPrefixNotAbsolute($class->getName(), $key, $value);
        }

        if (strpbrk($value, '{}') !== false) {
            throw RouteException::configuredPrefixHasParameter($class->getName(), $key, $value);
        }

        try {
            UrlPath::build($value);
        } catch (InvalidUriException $exception) {
            throw RouteException::configuredPrefixInvalidPath($class->getName(), $key, $value, $exception);
        }

        return new RoutePrefix(
            prefix: $this->joinPrefix($value, $prefix->prefix),
            namePrefix: $prefix->namePrefix,
        );
    }

    private function joinPrefix(
        string $prefix,
        string $path,
    ): string {
        if ($prefix === '') {
            return $path;
        }

        $joined = rtrim($prefix, '/') . '/' . ltrim($path, '/');

        return $joined === '/' ? $joined : rtrim($joined, '/');
    }

    /**
     * The class and its ancestors, root ancestor first.
     *
     * @return array<int, ReflectionClass>
     */
    private function classHierarchy(
        ReflectionClass $reflection,
    ): array {
        $hierarchy = [];
        $current = $reflection;

        while ($current !== false) {
            array_unshift($hierarchy, $current);
            $current = $current->getParentClass();
        }

        return $hierarchy;
    }

    /**
     * Middleware excluded by #[WithoutMiddleware] on a class or method.
     *
     * @return array<int, string>
     */
    private function getWithoutMiddleware(
        ReflectionClass|ReflectionMethod $reflection,
    ): array {
        return array_merge(...array_map(
            fn (ReflectionAttribute $attribute): array => $attribute->newInstance()->middleware,
            $reflection->getAttributes(WithoutMiddleware::class),
        ));
    }

    /**
     * Get middleware defined at the class level.
     *
     * @return array<string>
     * @throws RouteException
     */
    private function getClassMiddleware(
        ReflectionClass $reflection,
    ): array {
        $middlewareAttributes = $reflection->getAttributes(Middleware::class);
        if (empty($middlewareAttributes)) {
            return [];
        }

        try {
            $middleware = $middlewareAttributes[0]->newInstance();
        } catch (Error $e) {
            $missingClass = MarkoException::extractMissingClass($e);
            if ($missingClass !== null) {
                if (MarkoException::inferPackageName($missingClass) !== null) {
                    return [];
                }
                throw RouteException::attributeClassNotFound($reflection->getName(), $missingClass, $e);
            }
            throw $e;
        }

        return $middleware->middleware;
    }

    /**
     * Get middleware defined at the method level.
     *
     * @return array<string>
     * @throws RouteException
     */
    private function getMethodMiddleware(
        ReflectionMethod $method,
    ): array {
        $middlewareAttributes = $method->getAttributes(Middleware::class);
        if (empty($middlewareAttributes)) {
            return [];
        }

        try {
            $middleware = $middlewareAttributes[0]->newInstance();
        } catch (Error $e) {
            $missingClass = MarkoException::extractMissingClass($e);
            if ($missingClass !== null) {
                if (MarkoException::inferPackageName($missingClass) !== null) {
                    return [];
                }
                $controller = $method->getDeclaringClass()->getName();
                throw RouteException::attributeClassNotFound($controller, $missingClass, $e);
            }
            throw $e;
        }

        return $middleware->middleware;
    }

    /**
     * Check if a method has the DisableRoute attribute.
     */
    private function isRouteDisabled(
        ReflectionMethod $method,
    ): bool {
        return !empty($method->getAttributes(DisableRoute::class));
    }
}
