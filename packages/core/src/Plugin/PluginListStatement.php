<?php

declare(strict_types=1);

namespace Marko\Core\Plugin;

/**
 * One module's order list for one target method and timing.
 */
readonly class PluginListStatement
{
    /**
     * @param class-string $targetClass The canonical target: the Preference replacement, when there is one
     * @param 'before'|'after' $timing
     * @param array<int, class-string> $plugins Plugin classes in run order, including the OtherPlugins marker
     */
    public function __construct(
        public string $module,
        public string $source,
        public string $targetClass,
        public string $method,
        public string $timing,
        public array $plugins,
    ) {}
}
