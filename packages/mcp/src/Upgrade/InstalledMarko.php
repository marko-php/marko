<?php

declare(strict_types=1);

namespace Marko\Mcp\Upgrade;

/**
 * The marko/* packages Composer installed. The file is read on every call, because it changes while the server runs.
 */
readonly class InstalledMarko
{
    public function __construct(
        private string $installedJsonPath,
    ) {}

    /** @return array<string, string> name => version as Composer wrote it, sorted by name */
    public function packages(): array
    {
        if (! is_file($this->installedJsonPath)) {
            return [];
        }

        $data = json_decode((string) file_get_contents($this->installedJsonPath), associative: true);
        $packages = $data['packages'] ?? null;

        if (! is_array($packages)) {
            return [];
        }

        $result = [];

        foreach ($packages as $package) {
            $name = (string) ($package['name'] ?? '');

            if (str_starts_with($name, 'marko/')) {
                $result[$name] = (string) ($package['version'] ?? 'unknown');
            }
        }

        ksort($result);

        return $result;
    }

    /** The version of marko/core without the "v" of a release tag, or null when unknown. */
    public function version(): ?string
    {
        $version = $this->packages()['marko/core'] ?? null;

        return $version === null ? null : preg_replace('/^v(?=\d)/', '', $version);
    }
}
