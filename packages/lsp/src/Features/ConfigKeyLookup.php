<?php

declare(strict_types=1);

namespace Marko\Lsp\Features;

use Marko\CodeIndexer\ValueObject\ConfigFileEntry;
use Marko\CodeIndexer\ValueObject\ConfigKeyEntry;

/**
 * Decides whether a config key may be valid. It answers false only when the index proves
 * that the key does not exist.
 */
readonly class ConfigKeyLookup
{
    private const string DYNAMIC_TYPE = 'dynamic';

    /** @var array<string, true> */
    private array $knownKeys;

    /** @var array<string, true> */
    private array $knownParents;

    /** @var array<string, true> */
    private array $fileNames;

    /** @var array<string, true> */
    private array $openPrefixes;

    /**
     * @param list<ConfigKeyEntry> $keys
     * @param list<ConfigFileEntry> $files
     */
    public function __construct(
        array $keys,
        array $files,
    ) {
        $knownKeys = [];
        $knownParents = [];
        $openPrefixes = [];

        foreach ($keys as $entry) {
            foreach ($this->readAs($entry->key) as $key) {
                $knownKeys[$key] = true;

                for ($parent = $this->parentOf($key); $parent !== null; $parent = $this->parentOf($parent)) {
                    $knownParents[$parent] = true;
                }
            }

            // A value that is not static may hold an array, so nothing below it is known.
            if ($entry->type === self::DYNAMIC_TYPE) {
                $openPrefixes = [...$openPrefixes, ...$this->readAs($entry->key)];
            }
        }

        foreach ($files as $file) {
            foreach ($file->openPrefixes as $prefix) {
                $openPrefixes = [...$openPrefixes, ...$this->readAs($prefix)];
            }
        }

        $this->knownKeys = $knownKeys;
        $this->knownParents = $knownParents;
        $this->fileNames = array_fill_keys(array_map(fn (ConfigFileEntry $file): string => $file->name, $files), true);
        $this->openPrefixes = array_fill_keys($openPrefixes, true);
    }

    public function mayExist(
        string $key,
    ): bool {
        return isset($this->knownKeys[$key])
            || isset($this->knownParents[$key])
            || isset($this->fileNames[$key])
            || $this->isUnderOpenPrefix($key);
    }

    private function isUnderOpenPrefix(
        string $key,
    ): bool {
        for ($prefix = $key; $prefix !== null; $prefix = $this->parentOf($prefix)) {
            if (isset($this->openPrefixes[$prefix])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The ways a key of the index can be read: as it is, and without its scope. `store.default.currency`
     * and `store.scopes.eu.currency` are both read as `store.currency`, because a read does not show
     * the scope it resolves in.
     *
     * @return list<string>
     */
    private function readAs(
        string $key,
    ): array {
        if (preg_match('/^([^.]+)\.(?:default|scopes\.[^.]+)(?:\.(.+))?$/', $key, $match) !== 1) {
            return [$key];
        }

        return [$key, isset($match[2]) ? $match[1] . '.' . $match[2] : $match[1]];
    }

    private function parentOf(
        string $key,
    ): ?string {
        $dot = strrpos($key, '.');

        return $dot === false
            ? null
            : substr($key, 0, $dot);
    }
}
