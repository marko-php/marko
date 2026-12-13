<?php

declare(strict_types=1);

namespace Marko\CodeIndexer\Views;

use Marko\CodeIndexer\Cache\IndexCache;
use Marko\CodeIndexer\ValueObject\ConfigKeyEntry;
use Marko\CodeIndexer\ValueObject\ModuleInfo;

/**
 * The template extension the application renders, read from the indexed config
 * key view.extension the way the renderer merges it: the project's root config
 * first, then the enabled modules from strongest to weakest. A view driver
 * package sets the key in its own config, so this needs no list of drivers.
 */
readonly class ViewExtension
{
    private const string KEY = 'view.extension';

    /**
     * The first literal string value, with its dot (".latte"), or null when no
     * source sets one. A value that is not a literal string is skipped.
     *
     * @param list<ModuleInfo> $strongestFirst Enabled modules, the strongest first
     * @param list<ConfigKeyEntry> $configKeys
     */
    public function find(
        array $strongestFirst,
        array $configKeys,
    ): ?string {
        $owners = [
            IndexCache::ROOT_CONFIG_MODULE,
            ...array_map(fn (ModuleInfo $module): string => $module->name, $strongestFirst),
        ];

        foreach ($owners as $owner) {
            $entry = array_find(
                $configKeys,
                fn (ConfigKeyEntry $key): bool => $key->key === self::KEY
                    && $key->module === $owner
                    && $key->type === 'string'
                    && is_string($key->defaultValue),
            );

            if ($entry !== null) {
                return $entry->defaultValue;
            }
        }

        return null;
    }
}
