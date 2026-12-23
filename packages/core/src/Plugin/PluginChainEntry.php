<?php

declare(strict_types=1);

namespace Marko\Core\Plugin;

/**
 * One plugin's place in the chain of a target method and timing, whether it runs or not.
 */
readonly class PluginChainEntry
{
    /**
     * @param class-string $pluginClass
     * @param string $module The module the plugin belongs to
     * @param string|null $placedBy The module whose order list names the plugin; null when it runs at the marker
     * @param string|null $switchedBy The module that decided the on/off state; null when no module did
     */
    public function __construct(
        public string $pluginClass,
        public string $module,
        public bool $enabled,
        public ?string $placedBy = null,
        public ?string $switchedBy = null,
    ) {}
}
