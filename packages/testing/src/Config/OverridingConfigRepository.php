<?php

declare(strict_types=1);

namespace Marko\Testing\Config;

use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\ConfigValue;
use Marko\Config\Exceptions\ConfigException;
use Marko\Config\Exceptions\ConfigNotFoundException;

/**
 * Wraps another config repository and answers a few dot-path keys with fixed values.
 *
 * An override applies to every scope: a scoped read of an overridden key returns the
 * override, not a scoped value from the inner repository.
 */
readonly class OverridingConfigRepository implements ConfigRepositoryInterface
{
    /**
     * @param array<string, mixed> $overrides Values keyed by dot path, for example ['encryption.key' => '...']
     */
    public function __construct(
        private ConfigRepositoryInterface $configRepository,
        private array $overrides,
    ) {}

    /**
     * @throws ConfigNotFoundException
     */
    public function get(
        string $key,
        ?string $scope = null,
    ): mixed {
        if (array_key_exists($key, $this->overrides)) {
            return $this->overrides[$key];
        }

        $below = $this->overridesBelow($key . '.');

        if ($below === []) {
            return $this->configRepository->get($key, $scope);
        }

        $inner = $this->configRepository->has($key, $scope) ? $this->configRepository->get($key, $scope) : [];

        return $this->merge(is_array($inner) ? $inner : [], $below);
    }

    public function has(
        string $key,
        ?string $scope = null,
    ): bool {
        return array_key_exists($key, $this->overrides)
            || $this->overridesBelow($key . '.') !== []
            || $this->configRepository->has($key, $scope);
    }

    /**
     * @throws ConfigNotFoundException|ConfigException
     */
    public function getString(
        string $key,
        ?string $scope = null,
    ): string {
        return ConfigValue::toString($key, $this->get($key, $scope));
    }

    /**
     * @throws ConfigNotFoundException|ConfigException
     */
    public function getInt(
        string $key,
        ?string $scope = null,
    ): int {
        return ConfigValue::toInt($key, $this->get($key, $scope));
    }

    /**
     * @throws ConfigNotFoundException|ConfigException
     */
    public function getBool(
        string $key,
        ?string $scope = null,
    ): bool {
        return ConfigValue::toBool($key, $this->get($key, $scope));
    }

    /**
     * @throws ConfigNotFoundException|ConfigException
     */
    public function getFloat(
        string $key,
        ?string $scope = null,
    ): float {
        return ConfigValue::toFloat($key, $this->get($key, $scope));
    }

    /**
     * @return array<array-key, mixed>
     *
     * @throws ConfigNotFoundException|ConfigException
     */
    public function getArray(
        string $key,
        ?string $scope = null,
    ): array {
        return ConfigValue::toArray($key, $this->get($key, $scope));
    }

    /**
     * @return array<array-key, mixed>
     */
    public function all(
        ?string $scope = null,
    ): array {
        return $this->merge($this->configRepository->all($scope), $this->overrides);
    }

    public function withScope(
        string $scope,
    ): ConfigRepositoryInterface {
        return new self($this->configRepository->withScope($scope), $this->overrides);
    }

    /**
     * The overrides under $prefix ("encryption."), keyed by their path below it.
     *
     * @return array<string, mixed>
     */
    private function overridesBelow(
        string $prefix,
    ): array {
        $below = [];

        foreach ($this->overrides as $path => $value) {
            if (str_starts_with($path, $prefix)) {
                $below[substr($path, strlen($prefix))] = $value;
            }
        }

        return $below;
    }

    /**
     * @param array<array-key, mixed> $base
     * @param array<string, mixed> $overrides Values keyed by dot path
     * @return array<array-key, mixed>
     */
    private function merge(
        array $base,
        array $overrides,
    ): array {
        foreach ($overrides as $path => $value) {
            $base = $this->write($base, explode('.', $path), $value);
        }

        return $base;
    }

    /**
     * A numeric segment is a list index: the other entries of the list stay.
     *
     * @param array<array-key, mixed> $target
     * @param non-empty-list<string> $segments
     * @return array<array-key, mixed>
     */
    private function write(
        array $target,
        array $segments,
        mixed $value,
    ): array {
        $segment = array_shift($segments);

        if ($segments === []) {
            $target[$segment] = $value;

            return $target;
        }

        $child = $target[$segment] ?? [];
        $target[$segment] = $this->write(is_array($child) ? $child : [], $segments, $value);

        return $target;
    }
}
