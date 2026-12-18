<?php

declare(strict_types=1);

namespace Marko\Core\Support;

use Marko\Core\Attributes\Hidden;
use Marko\Core\Exceptions\HiddenPropertyException;
use ReflectionClass;
use ReflectionProperty;

/**
 * Says which properties of a class are marked #[Hidden] and returns an object without them.
 */
class HiddenProperties
{
    /** @var array<class-string, array<string, true>> a class never changes in a process; a class that throws is not stored */
    private static array $hiddenByClass = [];

    private function __construct() {}

    /**
     * @param class-string $class
     * @return array<string, true> the names of the hidden properties
     *
     * @throws HiddenPropertyException
     */
    public static function of(
        string $class,
    ): array {
        return self::$hiddenByClass[$class] ??= self::read($class);
    }

    /**
     * The public properties of the object without the hidden ones. get_object_vars() runs
     * here, outside the object's class, so protected and private properties never appear.
     *
     * @throws HiddenPropertyException
     */
    public static function omit(
        object $object,
    ): object {
        $hidden = self::of($object::class);

        if ($hidden === []) {
            return $object;
        }

        return (object) array_diff_key(get_object_vars($object), $hidden);
    }

    /**
     * @param class-string $class
     * @return array<string, true>
     *
     * @throws HiddenPropertyException
     */
    private static function read(
        string $class,
    ): array {
        $hidden = [];

        for (
            $reflection = new ReflectionClass($class);
            $reflection !== false;
            $reflection = $reflection->getParentClass()
        ) {
            foreach ($reflection->getProperties() as $property) {
                self::assertAttributesImported($property);

                if ($property->getAttributes(Hidden::class) === []) {
                    continue;
                }

                if (!$property->isPublic()) {
                    throw HiddenPropertyException::notInJson(
                        class: $property->getDeclaringClass()->getName(),
                        property: $property->getName(),
                        reason: 'JSON never contains a non-public property',
                    );
                }

                if ($property->isStatic()) {
                    throw HiddenPropertyException::notInJson(
                        class: $property->getDeclaringClass()->getName(),
                        property: $property->getName(),
                        reason: 'JSON never contains a static property',
                    );
                }

                $hidden[$property->getName()] = true;
            }
        }

        return $hidden;
    }

    /**
     * Only a name ending in Hidden is looked up, so no other attribute class is ever autoloaded.
     *
     * @throws HiddenPropertyException when an attribute class that does not exist is named Hidden
     */
    private static function assertAttributesImported(
        ReflectionProperty $property,
    ): void {
        foreach ($property->getAttributes() as $attribute) {
            $name = $attribute->getName();

            if (
                strcasecmp(substr($name, (int) strrpos('\\' . $name, '\\')), 'Hidden') === 0
                && !class_exists($name)
            ) {
                throw HiddenPropertyException::missingImport(
                    class: $property->getDeclaringClass()->getName(),
                    property: $property->getName(),
                    attribute: $name,
                );
            }
        }
    }
}
