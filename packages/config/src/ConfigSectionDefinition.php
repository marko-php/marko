<?php

declare(strict_types=1);

namespace Marko\Config;

use BackedEnum;
use Marko\Config\Attributes\ConfigKey;
use Marko\Config\Attributes\ConfigSection;
use Marko\Config\Attributes\ListOf;
use Marko\Config\Exceptions\ConfigSectionException;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use Time\Duration;

/**
 * Checks that a section class is one the hydrator can build, and says what to change when it is not.
 */
readonly class ConfigSectionDefinition
{
    private const array ENTRY_TYPES = ['string', 'int', 'float', 'bool'];

    private const array SCALAR_TYPES = [...self::ENTRY_TYPES, 'array', 'mixed'];

    /**
     * @param ReflectionClass<object> $reflection
     *
     * @throws ConfigSectionException
     */
    public function sectionName(
        ReflectionClass $reflection,
    ): string {
        $attribute = $reflection->getAttributes(ConfigSection::class)[0]
            ?? throw ConfigSectionException::missingAttribute($reflection->getName());

        return $attribute->newInstance()->name
            ?? throw ConfigSectionException::namelessRoot($reflection->getName());
    }

    /**
     * The constructor parameters of a section class, each one checked before any key is looked up.
     *
     * @param ReflectionClass<object> $reflection
     *
     * @return array<int, ReflectionParameter>
     *
     * @throws ConfigSectionException
     */
    public function parameters(
        ReflectionClass $reflection,
    ): array {
        $constructor = $reflection->getConstructor();

        if (
            $constructor === null
            || !$reflection->isInstantiable()
        ) {
            throw ConfigSectionException::notInstantiable($reflection->getName());
        }

        $parameters = $constructor->getParameters();

        foreach ($parameters as $parameter) {
            $this->check($parameter);
        }

        return $parameters;
    }

    /**
     * @throws ConfigSectionException
     */
    private function check(
        ReflectionParameter $parameter,
    ): void {
        $this->checkType($parameter);
        $this->checkListOf($parameter);
        $this->checkUnit($parameter);
    }

    /**
     * @throws ConfigSectionException
     */
    private function checkUnit(
        ReflectionParameter $parameter,
    ): void {
        $configKey = ($parameter->getAttributes(ConfigKey::class)[0] ?? null)?->newInstance();

        if (
            $configKey?->unit !== null
            && $parameter->getType()->getName() !== Duration::class
        ) {
            throw ConfigSectionException::unitWithoutDuration(
                class: $parameter->getDeclaringClass()->getName(),
                parameter: $parameter->getName(),
                type: $parameter->getType()->getName(),
            );
        }
    }

    /**
     * @throws ConfigSectionException
     */
    private function checkListOf(
        ReflectionParameter $parameter,
    ): void {
        $listOf = ($parameter->getAttributes(ListOf::class)[0] ?? null)?->newInstance();

        if ($listOf === null) {
            return;
        }

        if (
            $parameter->getType()->getName() !== 'array'
            || !$this->isEntryType($listOf->type)
        ) {
            throw ConfigSectionException::invalidListOf(
                class: $parameter->getDeclaringClass()->getName(),
                parameter: $parameter->getName(),
                type: $parameter->getType()->getName(),
                entryType: $listOf->type,
            );
        }
    }

    private function isEntryType(
        string $type,
    ): bool {
        return in_array($type, self::ENTRY_TYPES, true)
            || is_subclass_of($type, BackedEnum::class);
    }

    /**
     * @throws ConfigSectionException
     */
    private function checkType(
        ReflectionParameter $parameter,
    ): void {
        $type = $parameter->getType();

        if (
            $parameter->isVariadic()
            || !$type instanceof ReflectionNamedType
        ) {
            throw $this->unreadable(
                $parameter,
                $parameter->isVariadic()
                    ? 'variadic'
                    : (string) ($type ?? 'no type'),
            );
        }

        $name = $type->getName();

        if ($type->isBuiltin()) {
            if (!in_array($name, self::SCALAR_TYPES, true)) {
                throw $this->unreadable($parameter, $name);
            }

            return;
        }

        if (
            is_subclass_of($name, BackedEnum::class)
            || $name === Duration::class
        ) {
            return;
        }

        $attribute = class_exists($name) ? $this->sectionAttribute($name) : null;

        if ($attribute === null) {
            throw $this->unreadable($parameter, $name);
        }

        if ($attribute->name !== null) {
            throw ConfigSectionException::namedNestedSection(
                class: $parameter->getDeclaringClass()->getName(),
                parameter: $parameter->getName(),
                nestedClass: $name,
            );
        }
    }

    private function unreadable(
        ReflectionParameter $parameter,
        string $type,
    ): ConfigSectionException {
        return ConfigSectionException::unreadableType(
            class: $parameter->getDeclaringClass()->getName(),
            parameter: $parameter->getName(),
            type: $type,
        );
    }

    /**
     * @param class-string $class
     */
    private function sectionAttribute(
        string $class,
    ): ?ConfigSection {
        return (new ReflectionClass($class)->getAttributes(ConfigSection::class)[0] ?? null)?->newInstance();
    }
}
