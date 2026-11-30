<?php

declare(strict_types=1);

namespace Marko\Tests\Support\SensitiveParameter;

use JsonException;
use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use UnexpectedValueException;

/**
 * Lists the classes, interfaces, traits and enums shipped in `packages/{name}/src`.
 *
 * Walks each source directory with `RecursiveDirectoryIterator` (`glob()` has
 * no `**`) and maps every file to its class name through the package's PSR-4
 * autoload map. Files that declare nothing class-like (config, bootstrap
 * scripts) are skipped. `packages/testing` is skipped because its fakes are
 * test doubles, not production code.
 */
readonly class SensitiveParameterDiscovery
{
    private const string SKIPPED_PACKAGE = 'testing';

    /**
     * @return list<class-string>
     *
     * @throws JsonException|UnexpectedValueException
     */
    public function discover(
        string $packagesRoot,
    ): array {
        $classes = [];

        foreach (scandir($packagesRoot) ?: [] as $package) {
            $composerFile = $packagesRoot . '/' . $package . '/composer.json';

            if (
                $package === '.'
                || $package === '..'
                || $package === self::SKIPPED_PACKAGE
                || !is_file($composerFile)
            ) {
                continue;
            }

            foreach ($this->psr4Roots($composerFile, $packagesRoot . '/' . $package) as $namespace => $directory) {
                foreach ($this->phpFilesUnder($directory) as $file) {
                    if ($this->declaresClassLike($file)) {
                        $classes[] = $this->className($namespace, $directory, $file);
                    }
                }
            }
        }

        sort($classes);

        return $classes;
    }

    /**
     * @return array<string, string> namespace prefix => absolute source directory
     *
     * @throws JsonException
     */
    private function psr4Roots(
        string $composerFile,
        string $packageRoot,
    ): array {
        $composer = json_decode((string) file_get_contents($composerFile), true, flags: JSON_THROW_ON_ERROR);
        $roots = [];

        foreach ($composer['autoload']['psr-4'] ?? [] as $namespace => $directories) {
            foreach ((array) $directories as $directory) {
                $absolute = $packageRoot . '/' . rtrim($directory, '/');

                if (is_dir($absolute)) {
                    $roots[$namespace] = $absolute;
                }
            }
        }

        return $roots;
    }

    /**
     * @return list<string>
     *
     * @throws UnexpectedValueException
     */
    private function phpFilesUnder(
        string $directory,
    ): array {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        $files = [];

        foreach ($iterator as $fileInfo) {
            /** @var SplFileInfo $fileInfo */
            if (
                $fileInfo->isFile()
                && $fileInfo->getExtension() === 'php'
            ) {
                $files[] = $fileInfo->getPathname();
            }
        }

        return $files;
    }

    private function declaresClassLike(
        string $file,
    ): bool {
        return array_any(
            PhpToken::tokenize((string) file_get_contents($file)),
            fn (PhpToken $token): bool => $token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM]),
        );
    }

    /**
     * @return class-string
     */
    private function className(
        string $namespace,
        string $directory,
        string $file,
    ): string {
        $relative = substr($file, strlen($directory) + 1, -strlen('.php'));

        /** @var class-string */
        return $namespace . str_replace('/', '\\', $relative);
    }
}
