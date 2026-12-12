<?php

declare(strict_types=1);

namespace Marko\Database\Entity\Cast;

use BackedEnum;
use Marko\Database\Entity\PropertyMetadata;
use ReflectionEnum;
use ReflectionException;

/**
 * Built-in cast for BackedEnum properties, stored as their backing value.
 */
class EnumCast implements CastInterface
{
    /**
     * @throws ReflectionException
     */
    public function toPhp(
        mixed $value,
        PropertyMetadata $meta,
    ): mixed {
        /** @var class-string<BackedEnum> $enumClass */
        $enumClass = $meta->enumClass;

        if ($value instanceof $enumClass) {
            return $value;
        }

        if (
            is_string($value)
            && (string) (int) $value === $value
            && new ReflectionEnum($enumClass)->getBackingType()?->getName() === 'int'
        ) {
            $value = (int) $value;
        }

        return $enumClass::from($value);
    }

    public function toDatabase(
        mixed $value,
        PropertyMetadata $meta,
    ): mixed {
        return $value instanceof BackedEnum ? $value->value : $value;
    }
}
