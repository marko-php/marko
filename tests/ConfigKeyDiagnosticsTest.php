<?php

declare(strict_types=1);

use Marko\CodeIndexer\Cache\IndexCache;
use Marko\CodeIndexer\Config\ConfigScanner;
use Marko\CodeIndexer\ValueObject\ConfigFileEntry;
use Marko\CodeIndexer\ValueObject\ConfigKeyEntry;
use Marko\Lsp\Features\ConfigKeyFeature;

/**
 * The editor must not report a config key that the repository itself reads.
 *
 * It lives in the monorepo suite because it needs every package: each package is split into
 * its own repository, and a split repository has no other packages to scan. The index is
 * built by hand from packages/{package}/config; IndexCache::build() is never called, because
 * it writes .marko/index.cache to a fixed path.
 */

/**
 * @return array{keys: list<ConfigKeyEntry>, files: list<ConfigFileEntry>}
 */
function configKeyDiagnosticsIndexData(): array
{
    $scanner = new ConfigScanner();
    $keys = [];
    $files = [];

    foreach (glob(dirname(__DIR__) . '/packages/*/config', GLOB_ONLYDIR) ?: [] as $configDir) {
        $package = basename(dirname($configDir));
        array_push($keys, ...$scanner->scanDirectory($configDir, $package));
        array_push($files, ...$scanner->scanFilesInDirectory($configDir, $package));
    }

    return ['keys' => $keys, 'files' => $files];
}

/**
 * @param list<ConfigKeyEntry> $keys
 * @param list<ConfigFileEntry> $files
 */
function configKeyDiagnosticsFeature(
    array $keys,
    array $files,
): ConfigKeyFeature {
    /** @noinspection PhpMissingParentConstructorInspection - Test stub intentionally skips parent */
    $index = new class ($keys, $files) extends IndexCache
    {
        /**
         * @param list<ConfigKeyEntry> $keys
         * @param list<ConfigFileEntry> $files
         * @noinspection PhpMissingParentConstructorInspection
         */
        public function __construct(
            private readonly array $keys,
            private readonly array $files,
        ) {
            // Skip parent constructor
        }

        public function getConfigKeys(): array
        {
            return $this->keys;
        }

        public function getConfigFiles(): array
        {
            return $this->files;
        }
    };

    return new ConfigKeyFeature($index);
}

/**
 * @return list<string> the PHP files in packages/{package}/src
 */
function configKeyDiagnosticsSourceFiles(): array
{
    $files = [];

    foreach (glob(dirname(__DIR__) . '/packages/*/src', GLOB_ONLYDIR) ?: [] as $sourceDir) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sourceDir, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if (
                $file->isFile()
                && $file->getExtension() === 'php'
            ) {
                $files[] = $file->getPathname();
            }
        }
    }

    sort($files);

    return $files;
}

it('reports no config key errors in the packages of this repository', function (): void {
    $data = configKeyDiagnosticsIndexData();
    $feature = configKeyDiagnosticsFeature($data['keys'], $data['files']);
    $sourceFiles = configKeyDiagnosticsSourceFiles();
    $root = dirname(__DIR__) . '/';
    $reported = [];

    foreach ($sourceFiles as $sourceFile) {
        foreach ($feature->diagnostics((string) file_get_contents($sourceFile)) as $diagnostic) {
            $reported[] = substr($sourceFile, strlen($root))
                . ':' . ($diagnostic['range']['start']['line'] + 1)
                . ' ' . substr($diagnostic['message'], strlen('Unknown config key: '));
        }
    }

    expect($data['keys'])->not->toBeEmpty()
        ->and($data['files'])->not->toBeEmpty()
        ->and($sourceFiles)->not->toBeEmpty()
        ->and($feature->diagnostics("<?php\n\$config->getString('no-such-config-file.key');\n"))->toHaveCount(1)
        ->and($reported)->toBeEmpty(implode("\n", $reported));
});
