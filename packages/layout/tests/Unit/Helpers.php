<?php

declare(strict_types=1);

namespace Marko\Layout\Tests\Unit;

use Closure;
use Marko\Core\Container\ContainerInterface;

final class Helpers
{
    public static function stubContainer(): ContainerInterface
    {
        return new class () implements ContainerInterface
        {
            public function get(
                string $id,
            ): object {
                return new $id();
            }

            public function has(
                string $id,
            ): bool {
                return class_exists($id);
            }

            public function bind(
                string $interface,
                string|Closure $implementation,
            ): void {}

            public function singleton(string $id): void {}

            public function instance(
                string $id,
                object $instance,
            ): void {}

            public function call(
                Closure $callable,
                array $arguments = [],
            ): mixed {
                return $callable(...$arguments);
            }

            public function resolvedInstances(
                ?string $interface = null,
            ): array {
                return [];
            }
        };
    }
}
