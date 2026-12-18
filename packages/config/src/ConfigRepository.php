<?php

declare(strict_types=1);

namespace Marko\Config;

use Marko\Config\Exceptions\ConfigException;
use Marko\Config\Exceptions\ConfigNotFoundException;

readonly class ConfigRepository implements ConfigRepositoryInterface
{
    /**
     * @param array<mixed> $config
     */
    public function __construct(
        private array $config,
        private ?string $defaultScope = null,
    ) {}

    public function get(
        string $key,
        ?string $scope = null,
    ): mixed {
        $effectiveScope = $scope ?? $this->defaultScope;

        if ($effectiveScope !== null) {
            [$found, $value] = $this->resolveScopedKey($key, $effectiveScope);
            if ($found) {
                return $value;
            }
        }

        [$found, $value] = $this->resolveKey($key);

        if (!$found) {
            throw new ConfigNotFoundException($key);
        }

        return $value;
    }

    public function has(
        string $key,
        ?string $scope = null,
    ): bool {
        $effectiveScope = $scope ?? $this->defaultScope;

        if ($effectiveScope !== null) {
            [$found] = $this->resolveScopedKey($key, $effectiveScope);
            if ($found) {
                return true;
            }
        }

        [$found] = $this->resolveKey($key);

        return $found;
    }

    /**
     * @return array{0: bool, 1: mixed} [found, value]
     */
    private function resolveKey(
        string $key,
    ): array {
        $segments = explode('.', $key);
        $value = $this->config;

        foreach ($segments as $segment) {
            if (
                !is_array($value)
                || !array_key_exists($segment, $value)
            ) {
                return [false, null];
            }
            $value = $value[$segment];
        }

        return [true, $value];
    }

    /**
     * Resolve a key with scope support.
     *
     * For key 'store.currency' with scope 'us':
     * 1. First check: $config['store']['scopes']['us']['currency']
     * 2. Then fall back to: $config['store']['default']['currency']
     *
     * @return array{0: bool, 1: mixed} [found, value]
     */
    private function resolveScopedKey(
        string $key,
        string $scope,
    ): array {
        $segments = explode('.', $key);
        if (count($segments) < 2) {
            return [false, null];
        }

        $topKey = $segments[0];
        $restOfKey = implode('.', array_slice($segments, 1));

        // Try scope-specific value: $config[$topKey]['scopes'][$scope][$restOfKey]
        $scopedKey = "$topKey.scopes.$scope.$restOfKey";
        [$found, $value] = $this->resolveKey($scopedKey);
        if ($found) {
            return [true, $value];
        }

        // Try default value: $config[$topKey]['default'][$restOfKey]
        $defaultKey = "$topKey.default.$restOfKey";

        return $this->resolveKey($defaultKey);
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
     * @throws ConfigException|ConfigNotFoundException
     */
    public function getInt(
        string $key,
        ?string $scope = null,
    ): int {
        return ConfigValue::toInt($key, $this->get($key, $scope));
    }

    /**
     * @throws ConfigException|ConfigNotFoundException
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
     * @return array<mixed>
     * @throws ConfigNotFoundException|ConfigException
     */
    public function getArray(
        string $key,
        ?string $scope = null,
    ): array {
        return ConfigValue::toArray($key, $this->get($key, $scope));
    }

    /**
     * @return array<mixed>
     */
    public function all(
        ?string $scope = null,
    ): array {
        return $this->config;
    }

    public function withScope(
        string $scope,
    ): ConfigRepositoryInterface {
        return new self($this->config, $scope);
    }
}
