<?php

declare(strict_types=1);

namespace Marko\Core\Plugin;

/**
 * One module's statement that turns a plugin off or on, everywhere or on one target method.
 */
readonly class PluginSwitchStatement
{
    /**
     * @param class-string $pluginClass
     * @param class-string|null $targetClass The canonical target; null, like $method, for a whole-plugin statement
     */
    public function __construct(
        public string $module,
        public string $source,
        public string $pluginClass,
        public bool $enabled,
        public ?string $targetClass = null,
        public ?string $method = null,
    ) {}
}
