<?php

declare(strict_types=1);

namespace Marko\Tests\Support\UndeclaredDependencies;

use Composer\Autoload\ClassLoader;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionFunction;

/**
 * Finds packages whose shipped code uses another package its composer.json does not declare.
 */
readonly class UndeclaredDependencyScanner
{
    /** Owner of a name that no package provides. */
    private const string UNOWNED = '';

    /**
     * Top-level namespaces of PHP's own extensions, in lower case (names are case-insensitive).
     * A fixed list, so the verdict does not depend on which extensions are loaded where the
     * test runs.
     */
    private const array PHP_NAMESPACES = [
        'bcmath', 'dba', 'dom', 'ffi', 'ftp', 'filter', 'io', 'ldap', 'odbc', 'openssl',
        'pcntl', 'pdo', 'pgsql', 'random', 'snmp', 'soap', 'time', 'uri',
    ];

    /** The folders of a package that are not part of what it ships. */
    private const string NOT_SHIPPED = '#^(tests|vendor|node_modules)/#';

    /** @var array<string, array<string, mixed>> */
    private array $packages;

    private ClassLoader $loader;

    /**
     * @param array<string, array<string, string>> $optional
     */
    public function __construct(
        private string $packagesRoot,
        private string $vendorDir,
        private array $optional,
    ) {
        $this->packages = $this->readPackages();
        $this->loader = ClassLoader::getRegisteredLoaders()[realpath($this->vendorDir)];
    }

    /**
     * @return list<string>
     */
    public function problems(): array
    {
        $problems = [];

        foreach ($this->packages as $directory => $composer) {
            $name = $composer['name'];
            $declared = $this->declaredBy($composer);
            ['owned' => $uses, 'unowned' => $unowned] = $this->usesOf($directory, $name);

            foreach ($unowned as $symbol => $file) {
                $problems[] = "$name uses $symbol in $file, but no installed package provides it. "
                    . "Fix the name, or add the package that provides it to require in packages/$directory/composer.json.";
            }

            foreach (array_keys($this->optional[$name] ?? []) as $owner) {
                if (isset($declared[$owner])) {
                    $problems[] = "$name lists $owner as optional but requires it. "
                        . 'Remove it from tests/optional-dependencies.php.';
                } elseif (!isset($uses[$owner])) {
                    $problems[] = "$name lists $owner as optional but no longer uses it. "
                        . 'Remove it from tests/optional-dependencies.php.';
                }
            }

            foreach ($uses as $owner => $use) {
                if (isset($declared[$owner])) {
                    continue;
                }

                if (isset($this->optional[$name][$owner])) {
                    if (!isset($composer['suggest'][$owner])) {
                        $problems[] = "$name lists $owner as optional but does not suggest it. "
                            . "Add it to suggest in packages/$directory/composer.json.";
                    }

                    continue;
                }

                $problems[] = "$name uses $owner ({$use['symbol']} in {$use['file']}) but does not require it. "
                    . "Add \"$owner\" to require in packages/$directory/composer.json, or if the use is optional, "
                    . 'add it to suggest there and to tests/optional-dependencies.php with the reason.';
            }
        }

        return $problems;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function readPackages(): array
    {
        $packages = [];

        foreach (glob($this->packagesRoot . '/*/composer.json') as $path) {
            $packages[basename(dirname($path))] = json_decode(file_get_contents($path), true);
        }

        return $packages;
    }

    /**
     * What a package requires, with what the metapackages it requires bring along.
     *
     * @param array<string, mixed> $composer
     *
     * @return array<string, true>
     */
    private function declaredBy(
        array $composer,
    ): array {
        $declared = [];

        foreach (array_keys($composer['require'] ?? []) as $required) {
            $declared[$required] = true;
            $bundle = array_find($this->packages, fn (array $package): bool => $package['name'] === $required);

            if (($bundle['type'] ?? null) === 'metapackage') {
                $declared += array_fill_keys(array_keys($bundle['require'] ?? []), true);
            }
        }

        return $declared;
    }

    /**
     * The first use of every other package in the files of one package, and the names
     * nothing owns.
     *
     * @return array{owned: array<string, array{symbol: string, file: string}>, unowned: array<string, string>}
     */
    private function usesOf(
        string $directory,
        string $name,
    ): array {
        $root = $this->packagesRoot . '/' . $directory . '/';
        $sources = array_map(SourceSymbols::ofFile(?), $this->filesOf($root));
        $declared = array_merge(
            ...array_map(fn (SourceSymbols $source): array => $source->declared, array_values($sources)),
        );
        $owned = [];
        $unowned = [];

        foreach ($sources as $path => $source) {
            $file = substr($path, strlen($root));
            $symbols = [];

            foreach ($source->classes as $class) {
                $symbols[$class] = $this->ownerOfClass($class);
            }

            foreach ($source->functions as $function) {
                $symbols += $this->ownerOfFunction($function['candidates'], $function['explicit']);
            }

            foreach ($symbols as $symbol => $owner) {
                if (
                    $owner === null
                    || $owner === $name
                    || in_array($symbol, $declared, true)
                ) {
                    continue;
                }

                if ($owner === self::UNOWNED) {
                    $unowned[$symbol] ??= $file;

                    continue;
                }

                $owned[$owner] ??= ['symbol' => $symbol, 'file' => $file];
            }
        }

        return ['owned' => $owned, 'unowned' => $unowned];
    }

    /**
     * @return array<string, string>
     */
    private function filesOf(
        string $directory,
    ): array {
        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory)) as $file) {
            $relative = substr($file->getPathname(), strlen($directory));

            if (
                $file->getExtension() === 'php'
                && preg_match(self::NOT_SHIPPED, $relative) !== 1
            ) {
                $files[$file->getPathname()] = $file->getPathname();
            }
        }

        return $files;
    }

    /**
     * @return string|null the owning package, self::UNOWNED, or null for what is not a package's
     */
    private function ownerOfClass(
        string $class,
    ): ?string {
        if (
            !str_contains($class, '\\')
            || str_starts_with($class, 'Composer\\Autoload\\')
            || $class === 'Composer\\InstalledVersions'
            || in_array(strtolower(explode('\\', $class)[0]), self::PHP_NAMESPACES, true)
        ) {
            return null;
        }

        foreach ($this->packages as $directory => $composer) {
            foreach ($composer['autoload']['psr-4'] ?? [] as $prefix => $path) {
                if (!str_starts_with($class, $prefix)) {
                    continue;
                }

                $file = $this->packagesRoot . '/' . $directory . '/' . $path
                    . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

                if (is_file($file)) {
                    return $composer['name'];
                }
            }
        }

        $file = $this->loader->findFile($class);

        return $file === false
            ? self::UNOWNED
            : $this->ownerOfFile($file);
    }

    /**
     * @param list<string> $candidates
     *
     * @return array<string, string|null> the function that was meant, with its owner
     */
    private function ownerOfFunction(
        array $candidates,
        bool $explicit,
    ): array {
        $existing = array_find($candidates, function_exists(?));

        if ($existing !== null) {
            $reflection = new ReflectionFunction($existing);

            return [$existing => $reflection->isInternal() ? null : $this->ownerOfFile($reflection->getFileName())];
        }

        $candidate = $candidates[0];

        return [$candidate => ($explicit && str_contains($candidate, '\\'))
            ? self::UNOWNED
            : null];
    }

    private function ownerOfFile(
        string $file,
    ): string {
        $path = realpath($file);

        $package = array_find(
            $this->packages,
            fn (array $composer, string $directory): bool => str_starts_with(
                $path,
                realpath($this->packagesRoot . '/' . $directory) . '/',
            ),
        );

        if ($package !== null) {
            return $package['name'];
        }

        if (!str_starts_with($path, realpath($this->vendorDir) . '/')) {
            return self::UNOWNED;
        }

        $relative = substr($path, strlen(realpath($this->vendorDir)) + 1);

        return implode('/', array_slice(explode('/', $relative), 0, 2));
    }
}
