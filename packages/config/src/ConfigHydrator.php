<?php

declare(strict_types=1);

namespace Marko\Config;

use Marko\Config\Attributes\ConfigKey;
use Marko\Config\Attributes\ConfigSection;
use Marko\Config\Attributes\ListOf;
use Marko\Config\Exceptions\ConfigException;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Config\Exceptions\ConfigSectionException;
use Marko\Core\Exceptions\InvalidDurationException;
use ReflectionClass;
use ReflectionParameter;
use SensitiveParameter;

/**
 * Builds an object from the config section named by its #[ConfigSection] attribute.
 */
readonly class ConfigHydrator
{
    public function __construct(
        private ConfigRepositoryInterface $configRepository,
        private ConfigTypeConverter $typeConverter = new ConfigTypeConverter(),
        private ConfigSectionDefinition $definition = new ConfigSectionDefinition(),
    ) {}

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     *
     * @throws ConfigException|InvalidDurationException
     */
    public function hydrate(
        string $class,
    ): object {
        $reflection = new ReflectionClass($class);

        $arguments = $this->arguments($reflection, $this->definition->sectionName($reflection), [$class]);

        return new $class(...$arguments);
    }

    /**
     * @param ReflectionClass<object> $reflection
     * @param array<int, class-string> $chain The classes being hydrated, outermost first
     *
     * @return array<string, mixed> Named arguments; a parameter whose key is missing and that has a default is left out
     *
     * @throws ConfigException|InvalidDurationException
     */
    private function arguments(
        ReflectionClass $reflection,
        string $section,
        array $chain,
    ): array {
        $arguments = [];

        foreach ($this->definition->parameters($reflection) as $parameter) {
            $key = $section . '.' . $this->keyFor($parameter);
            $nestedClass = $this->nestedClass($parameter);

            if ($nestedClass !== null) {
                $arguments[$parameter->getName()] = $this->nested(
                    $parameter,
                    $nestedClass,
                    $key,
                    $this->enter($nestedClass, $chain),
                );

                continue;
            }

            if (!$this->configRepository->has($key)) {
                if ($parameter->isDefaultValueAvailable()) {
                    continue;
                }

                throw $this->missing($key, $parameter);
            }

            $arguments[$parameter->getName()] = $this->convert($parameter, $key, $this->configRepository->get($key));
        }

        return $arguments;
    }

    /**
     * The class of a parameter that is a nested section, a class marked with a nameless #[ConfigSection].
     *
     * @return class-string|null
     */
    private function nestedClass(
        ReflectionParameter $parameter,
    ): ?string {
        $class = $parameter->getType()->getName();

        if (!class_exists($class)) {
            return null;
        }

        $attribute = new ReflectionClass($class)->getAttributes(ConfigSection::class)[0] ?? null;

        return ($attribute !== null && $attribute->newInstance()->name === null)
            ? $class
            : null;
    }

    /**
     * Adds a nested class to the chain, and refuses one that is already in it: it would be built without end.
     *
     * @param class-string $class
     * @param array<int, class-string> $chain
     *
     * @return array<int, class-string>
     *
     * @throws ConfigSectionException
     */
    private function enter(
        string $class,
        array $chain,
    ): array {
        if (in_array($class, $chain, true)) {
            throw ConfigSectionException::nestedLoop([...$chain, $class]);
        }

        return [...$chain, $class];
    }

    /**
     * @param class-string $class
     * @param array<int, class-string> $chain Including $class
     *
     * @throws ConfigException|InvalidDurationException
     */
    private function nested(
        ReflectionParameter $parameter,
        string $class,
        string $key,
        array $chain,
    ): ?object {
        if ($this->configRepository->has($key)) {
            $value = $this->configRepository->get($key);

            if (
                $value === null
                && $parameter->getType()->allowsNull()
            ) {
                return null;
            }

            ConfigValue::toArray($key, $value);
        } elseif (
            $parameter->isDefaultValueAvailable()
            && !$this->isConfigured($class, $key, $chain)
        ) {
            return $parameter->getDefaultValue();
        }

        $arguments = $this->arguments(new ReflectionClass($class), $key, $chain);

        return new $class(...$arguments);
    }

    /**
     * Whether any key the nested class reads (the keys of nested classes in it included) exists below $key.
     *
     * A repository with flat dot keys answers has() false for the parent key, so the parent alone says nothing.
     *
     * @param class-string $class
     * @param array<int, class-string> $chain Including $class
     *
     * @throws ConfigSectionException
     */
    private function isConfigured(
        string $class,
        string $key,
        array $chain,
    ): bool {
        return array_any(
            $this->definition->parameters(new ReflectionClass($class)),
            function (ReflectionParameter $parameter) use ($key, $chain): bool {
                $parameterKey = $key . '.' . $this->keyFor($parameter);
                $nestedClass = $this->nestedClass($parameter);

                return $this->configRepository->has($parameterKey)
                    || (
                        $nestedClass !== null
                        && $this->isConfigured($nestedClass, $parameterKey, $this->enter($nestedClass, $chain))
                    );
            },
        );
    }

    private function missing(
        string $key,
        ReflectionParameter $parameter,
    ): ConfigException {
        $defaultKey = $this->defaultLevelKey($key);

        if ($this->configRepository->has($defaultKey)) {
            return ConfigSectionException::scopedKey(
                key: $key,
                defaultKey: $defaultKey,
                class: $parameter->getDeclaringClass()->getName(),
            );
        }

        return new ConfigNotFoundException(
            key: $key,
            context: sprintf(
                'Required by $%s of %s',
                $parameter->getName(),
                $parameter->getDeclaringClass()->getName(),
            ),
        );
    }

    /**
     * Where ConfigRepository looks for the default of a scoped key: "default" follows the first segment.
     */
    private function defaultLevelKey(
        string $key,
    ): string {
        [$first, $rest] = explode('.', $key, 2);

        return $first . '.default.' . $rest;
    }

    /**
     * @throws ConfigException|InvalidDurationException
     */
    private function convert(
        ReflectionParameter $parameter,
        string $key,
        #[SensitiveParameter] mixed $value,
    ): mixed {
        if (
            $value === null
            && $parameter->getType()->allowsNull()
        ) {
            return null;
        }

        $listOf = ($parameter->getAttributes(ListOf::class)[0] ?? null)?->newInstance();

        if ($listOf !== null) {
            return $this->toList($listOf->type, $key, $value);
        }

        return $this->typeConverter->convert(
            $parameter->getType()->getName(),
            $key,
            $value,
            $this->configKey($parameter)?->unit,
        );
    }

    /**
     * @return array<int, mixed>
     *
     * @throws ConfigException|InvalidDurationException
     */
    private function toList(
        string $type,
        string $key,
        #[SensitiveParameter] mixed $value,
    ): array {
        $list = ConfigValue::toArray($key, $value);

        if (!array_is_list($list)) {
            throw ConfigSectionException::keyedList($key);
        }

        $entries = [];

        foreach ($list as $index => $entry) {
            $entries[] = $this->typeConverter->convert($type, $key . '.' . $index, $entry);
        }

        return $entries;
    }

    private function keyFor(
        ReflectionParameter $parameter,
    ): string {
        return $this->configKey($parameter)->key
            ?? strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $parameter->getName()));
    }

    private function configKey(
        ReflectionParameter $parameter,
    ): ?ConfigKey {
        return ($parameter->getAttributes(ConfigKey::class)[0] ?? null)?->newInstance();
    }
}
