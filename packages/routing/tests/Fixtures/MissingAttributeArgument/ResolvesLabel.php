<?php

declare(strict_types=1);

namespace Test\MissingAttributeArgument;

use Attribute;
use Marko\Core\Container\ContainerInterface;
use Marko\Routing\Attributes\ResolvesParameterInterface;
use Marko\Routing\Http\Request;
use Marko\Routing\RouteDefinition;
use ReflectionParameter;

#[Attribute(Attribute::TARGET_PARAMETER)]
readonly class ResolvesLabel implements ResolvesParameterInterface
{
    public function __construct(
        public string $label,
    ) {}

    public function validate(
        ReflectionParameter $parameter,
        RouteDefinition $route,
    ): void {}

    public function resolve(
        ReflectionParameter $parameter,
        array $routeParameters,
        Request $request,
        ContainerInterface $container,
    ): string {
        return $this->label;
    }
}
