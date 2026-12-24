<?php

declare(strict_types=1);

namespace Marko\Tests\Support\Rector;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Runs the repository's real Rector, with only the PositionalArgumentsRector rule, against a fixture.
 *
 * Fixtures use the `.inc` extension so the pre-commit hook, the php-cs-fixer Finder, Rector and
 * Pest discovery all skip them. Each run copies the fixture to a unique temp `.php` file next to
 * a generated config and a cache of its own (safe under `--parallel`), and removes them afterwards.
 */
readonly class RectorRunner
{
    private const array PARATEST_VARIABLES = ['PARATEST', 'TEST_TOKEN', 'UNIQUE_TEST_TOKEN'];

    private string $repoRoot;

    public function __construct()
    {
        $this->repoRoot = dirname(__DIR__, 3);
    }

    /**
     * Runs Rector on a copy of the fixture and returns the resulting source.
     *
     * @throws RuntimeException when Rector does not exit with 0
     */
    public function process(
        string $fixturePath,
    ): string {
        $source = $this->readFile($fixturePath);
        $tempDir = realpath(sys_get_temp_dir()) . '/marko-rector-' . bin2hex(random_bytes(8));

        $cacheDirectory = $tempDir . '/cache';

        // Rector requires the container cache directory to exist.
        if (
            !mkdir($cacheDirectory, 0700, true)
            && !is_dir($cacheDirectory)
        ) {
            throw new RuntimeException("Could not create temp directory $cacheDirectory");
        }

        try {
            $file = $tempDir . '/' . pathinfo($fixturePath, PATHINFO_FILENAME) . '.php';
            $config = $tempDir . '/rector-config.php';
            $this->writeFile($file, $source);
            $this->writeFile($config, $this->config($cacheDirectory));

            $this->run([
                $this->repoRoot . '/vendor/bin/rector',
                'process',
                '--config=' . $config,
                $file,
            ]);

            return $this->readFile($file);
        } finally {
            $this->removeDirectory($tempDir);
        }
    }

    private function config(
        string $cacheDirectory,
    ): string {
        $rule = var_export($this->repoRoot . '/tools/rector/src/PositionalArgumentsRector.php', true);
        $cache = var_export($cacheDirectory, true);

        return <<<PHP
<?php

declare(strict_types=1);

use Marko\Tools\Rector\PositionalArgumentsRector;
use Rector\Config\RectorConfig;

require_once $rule;

return RectorConfig::configure()
    ->withRules([PositionalArgumentsRector::class])
    ->withoutParallel()
    ->withCache(cacheDirectory: $cache, containerCacheDirectory: $cache);

PHP;
    }

    /**
     * Runs a command from the repository root.
     *
     * @param list<string> $command
     *
     * @throws RuntimeException when the command does not exit with 0
     */
    private function run(
        array $command,
    ): void {
        // One pipe for both streams, so a full stderr buffer cannot block the child.
        $process = proc_open(
            $command,
            [
                1 => ['pipe', 'w'],
                2 => ['redirect', 1],
            ],
            $pipes,
            $this->repoRoot,
            $this->environment(),
        );

        if (!is_resource($process)) {
            throw new RuntimeException('Could not start ' . $command[0]);
        }

        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exitCode = proc_close($process);

        if ($exitCode !== 0) {
            throw new RuntimeException('Command ' . $command[0] . " exited with $exitCode:\n$output");
        }
    }

    /**
     * The parent environment minus the paratest variables, so the child is not a worker of the parent run.
     *
     * @return array<string, string>
     */
    private function environment(): array
    {
        return array_filter(
            getenv(),
            fn (string $name): bool => !in_array($name, self::PARATEST_VARIABLES, true)
                && !str_starts_with($name, 'PEST_PARALLEL'),
            ARRAY_FILTER_USE_KEY,
        );
    }

    private function removeDirectory(
        string $directory,
    ): void {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($entries as $entry) {
            if (
                $entry->isDir()
                && !$entry->isLink()
            ) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }

        rmdir($directory);
    }

    private function readFile(
        string $path,
    ): string {
        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException("Could not read $path");
        }

        return $contents;
    }

    private function writeFile(
        string $path,
        string $contents,
    ): void {
        if (file_put_contents($path, $contents) === false) {
            throw new RuntimeException("Could not write $path");
        }
    }
}
