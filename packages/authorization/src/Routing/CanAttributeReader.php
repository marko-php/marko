<?php

declare(strict_types=1);

namespace Marko\Authorization\Routing;

use Marko\Authorization\Attributes\Can;
use Marko\Routing\ControllerAttributeReader;
use ReflectionException;

/**
 * Reads the #[Can] that protects a controller action.
 *
 * The controller's parent classes are searched too, so a subclassed controller
 * (a #[Preference] replacement or a child of an abstract base) keeps its
 * ancestors' #[Can]. The nearest method-level #[Can] in the hierarchy wins,
 * then the nearest class-level one. Shared by
 * AuthorizationMiddleware (per request) and CanRouteFinder (boot check), so
 * both agree on which routes #[Can] protects.
 */
readonly class CanAttributeReader
{
    public function __construct(
        private ControllerAttributeReader $controllerAttributeReader = new ControllerAttributeReader(),
    ) {}

    /**
     * @param class-string $controller
     *
     * @throws ReflectionException
     */
    public function read(
        string $controller,
        string $action,
    ): ?Can {
        return $this->controllerAttributeReader->first($controller, $action, Can::class);
    }
}
