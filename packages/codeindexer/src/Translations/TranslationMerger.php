<?php

declare(strict_types=1);

namespace Marko\CodeIndexer\Translations;

use Marko\CodeIndexer\ValueObject\TranslationEntry;

/**
 * Keeps the entries that exist at runtime, the way the translation loader
 * merges its files with array_replace_recursive(): the strongest source wins
 * for each key, and a value and a section replace each other.
 */
readonly class TranslationMerger
{
    /**
     * @param list<TranslationEntry> $entries Strongest source first
     * @return list<TranslationEntry>
     */
    public function merge(
        array $entries,
    ): array {
        $keptKeys = [];
        $keptSections = [];
        $kept = [];

        foreach ($entries as $entry) {
            $scope = $entry->namespace . "\0" . $entry->locale . "\0";
            $id = $scope . $entry->key;

            if (
                isset($keptKeys[$id])
                || isset($keptSections[$id])
                || $this->hasKeptValueAbove($keptKeys, $scope, $entry->key)
            ) {
                continue;
            }

            $keptKeys[$id] = true;

            foreach ($this->sectionsAbove($entry->key) as $section) {
                $keptSections[$scope . $section] = true;
            }

            $kept[] = $entry;
        }

        return $kept;
    }

    /**
     * @param array<string, true> $keptKeys
     */
    private function hasKeptValueAbove(
        array $keptKeys,
        string $scope,
        string $key,
    ): bool {
        return array_any(
            $this->sectionsAbove($key),
            fn (string $section): bool => isset($keptKeys[$scope . $section]),
        );
    }

    /**
     * The keys of the sections around a key: `a.b` and `a` for `a.b.c`.
     *
     * @return list<string>
     */
    private function sectionsAbove(
        string $key,
    ): array {
        $sections = [];
        $position = strrpos($key, '.');

        while ($position !== false) {
            $key = substr($key, 0, $position);
            $sections[] = $key;
            $position = strrpos($key, '.');
        }

        return $sections;
    }
}
