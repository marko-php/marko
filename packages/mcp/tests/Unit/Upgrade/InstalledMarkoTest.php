<?php

declare(strict_types=1);

use Marko\Mcp\Upgrade\InstalledMarko;

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir() . '/marko-installed-' . bin2hex(random_bytes(8));
    mkdir($this->directory);
    $this->installedJsonPath = $this->directory . '/installed.json';
});

afterEach(function (): void {
    if (is_file($this->installedJsonPath)) {
        unlink($this->installedJsonPath);
    }

    rmdir($this->directory);
});

/**
 * @param array<string, string> $versions name => version
 */
function writeInstalledJson(
    string $path,
    array $versions,
): void {
    $packages = [];

    foreach ($versions as $name => $version) {
        $packages[] = ['name' => $name, 'version' => $version];
    }

    file_put_contents($path, json_encode(['packages' => $packages], JSON_THROW_ON_ERROR));
}

it('reads the Marko version from the installed marko/core package', function (): void {
    $installedMarko = new InstalledMarko($this->installedJsonPath);
    writeInstalledJson($this->installedJsonPath, ['marko/cli' => 'v0.17.2', 'marko/core' => 'v0.18.0']);

    $tagged = $installedMarko->version();
    writeInstalledJson($this->installedJsonPath, ['marko/core' => '0.19.0']);

    expect($tagged)->toBe('0.18.0')
        ->and($installedMarko->version())->toBe('0.19.0');
});

it('keeps a development version as it is', function (): void {
    writeInstalledJson($this->installedJsonPath, ['marko/core' => 'dev-develop']);

    expect(new InstalledMarko($this->installedJsonPath)->version())->toBe('dev-develop');
});

it('reports no version when installed.json is missing or lacks marko/core', function (): void {
    $installedMarko = new InstalledMarko($this->installedJsonPath);

    $missing = $installedMarko->version();
    writeInstalledJson($this->installedJsonPath, ['marko/cli' => 'v0.18.0']);

    expect($missing)->toBeNull()
        ->and($installedMarko->version())->toBeNull();
});
