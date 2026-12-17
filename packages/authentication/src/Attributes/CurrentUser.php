<?php

declare(strict_types=1);

namespace Marko\Authentication\Attributes;

use Attribute;
use Marko\Authentication\AuthManager;
use Marko\Authentication\Exceptions\AuthException;
use Marko\Core\Container\ContainerInterface;
use Marko\Routing\Attributes\ResolvesParameterInterface;
use Marko\Routing\Exceptions\RouteException;
use Marko\Routing\Http\Request;
use Marko\Routing\RouteDefinition;
use ReflectionException;
use ReflectionNamedType;
use ReflectionParameter;
use Throwable;

/**
 * Gives a controller action the user of a guard, with the type the parameter declares.
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
readonly class CurrentUser implements ResolvesParameterInterface
{
    public function __construct(
        public ?string $guard = null,
    ) {}

    /**
     * @throws RouteException
     */
    public function validate(
        ReflectionParameter $parameter,
        RouteDefinition $route,
    ): void {
        $this->declaredClass($parameter, $route);
    }

    /**
     * Checks the parameter again: validate() does not run on a boot from the discovery cache.
     *
     * @throws AuthException|RouteException|Throwable
     */
    public function resolve(
        ReflectionParameter $parameter,
        array $routeParameters,
        Request $request,
        ContainerInterface $container,
    ): mixed {
        $declaredClass = $this->declaredClass($parameter);
        $guard = $container->get(AuthManager::class)->guard($this->guard);
        $user = $guard->user();

        if ($user === null) {
            return $this->valueForGuest($parameter, $guard->getName());
        }

        if (!$user instanceof $declaredClass) {
            throw AuthException::currentUserTypeMismatch(
                guard: $guard->getName(),
                declaredClass: $declaredClass,
                userClass: $user::class,
            );
        }

        return $user;
    }

    /**
     * @return class-string
     * @throws RouteException
     */
    private function declaredClass(
        ReflectionParameter $parameter,
        ?RouteDefinition $route = null,
    ): string {
        $type = $parameter->getType();

        $reason = match (true) {
            $type === null => 'it has no type',
            !$type instanceof ReflectionNamedType => "its type '$type' is a union or intersection, so it does not name one class",
            $type->isBuiltin() => "its type '$type' is not a class or interface",
            !$this->exists($type->getName()) => "the class or interface '{$type->getName()}' does not exist",
            default => null,
        };

        if ($reason !== null) {
            throw RouteException::invalidParameterAttribute(
                parameter: $parameter,
                attribute: self::class,
                reason: $reason,
                suggestion: 'Declare the parameter with the one class or interface of your user, for example #[CurrentUser] User $user, and check that it is imported',
                route: $route,
            );
        }

        return $type->getName();
    }

    private function exists(
        string $name,
    ): bool {
        return class_exists($name)
            || interface_exists($name);
    }

    /**
     * @throws AuthException|ReflectionException
     */
    private function valueForGuest(
        ReflectionParameter $parameter,
        string $guardName,
    ): mixed {
        if ($parameter->isDefaultValueAvailable()) {
            return $parameter->getDefaultValue();
        }

        if ($parameter->allowsNull()) {
            return null;
        }

        throw AuthException::currentUserMissing(
            guard: $guardName,
            controller: $parameter->getDeclaringClass()->getName(),
            action: $parameter->getDeclaringFunction()->getName(),
            parameter: $parameter->getName(),
        );
    }
}
