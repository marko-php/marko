<?php

declare(strict_types=1);

namespace Marko\Tests\Support\ApiCheck;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * A throwaway git repository that the repository's real `tools/api-check.php` checks.
 */
readonly class ApiCheckRepository
{
    private function __construct(
        private string $path,
    ) {}

    public static function create(): self
    {
        $repository = self::createPlainDirectory();
        $repository->git('init', '--quiet');

        return $repository;
    }

    /**
     * A directory that is no git repository.
     */
    public static function createPlainDirectory(): self
    {
        $path = realpath(sys_get_temp_dir()) . '/marko-api-check-' . bin2hex(random_bytes(8));
        $repository = new self($path);
        $repository->makeDirectory($path);

        return $repository;
    }

    public function write(
        string $relativePath,
        string $contents,
    ): void {
        $this->makeDirectory(dirname($this->path . '/' . $relativePath));

        if (file_put_contents($this->path . '/' . $relativePath, $contents) === false) {
            throw new RuntimeException("Could not write $relativePath in $this->path");
        }
    }

    public function delete(
        string $relativePath,
    ): void {
        unlink($this->path . '/' . $relativePath);
    }

    /**
     * Commits everything and returns the hash. The identity is passed in because CI has none.
     */
    public function commit(): string
    {
        $this->git('add', '--all');
        $this->git(
            '-c',
            'user.name=Fixture',
            '-c',
            'user.email=fixture@example.com',
            '-c',
            'commit.gpgsign=false',
            'commit',
            '--quiet',
            '--no-verify',
            '--allow-empty',
            '--message=Fixture',
        );

        return trim($this->git('rev-parse', 'HEAD'));
    }

    /**
     * Runs git in the repository and returns its output.
     */
    public function git(
        string ...$arguments,
    ): string {
        $result = $this->execute(['git', ...$arguments], $this->path);

        if ($result['exitCode'] !== 0) {
            throw new RuntimeException('git ' . implode(' ', $arguments) . " failed:\n" . $result['error']);
        }

        return $result['output'];
    }

    /**
     * Runs the check from the repository's root, or from a directory inside it.
     *
     * @param list<string> $arguments
     *
     * @return array{exitCode: int, output: string, error: string, all: string}
     */
    public function check(
        array $arguments,
        string $directory = '',
    ): array {
        $script = dirname(__DIR__, 3) . '/tools/api-check.php';

        return $this->execute([PHP_BINARY, $script, ...$arguments], $this->path . '/' . $directory);
    }

    public function remove(): void
    {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            if (
                $item->isDir()
                && !$item->isLink()
            ) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }

        rmdir($this->path);
    }

    /**
     * @param list<string> $command
     *
     * @return array{exitCode: int, output: string, error: string, all: string}
     */
    private function execute(
        array $command,
        string $directory,
    ): array {
        // The error stream goes to a file, so a full pipe cannot block the child while the output is read.
        $errorFile = tmpfile();
        $process = proc_open(
            $command,
            [
                1 => ['pipe', 'w'],
                2 => $errorFile,
            ],
            $pipes,
            $directory,
            $this->environment(),
        );

        if (!is_resource($process)) {
            throw new RuntimeException('Could not start ' . implode(' ', $command));
        }

        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exitCode = proc_close($process);

        rewind($errorFile);
        $error = (string) stream_get_contents($errorFile);
        fclose($errorFile);

        return [
            'exitCode' => $exitCode,
            'output' => $output,
            'error' => $error,
            'all' => "exit $exitCode\nstdout:\n$output\nstderr:\n$error",
        ];
    }

    /**
     * The parent environment minus the paratest variables and any git variables that would
     * point the child at another repository.
     *
     * @return array<string, string>
     */
    private function environment(): array
    {
        return array_filter(
            getenv(),
            fn (string $name): bool => !in_array($name, ['PARATEST', 'TEST_TOKEN', 'UNIQUE_TEST_TOKEN'], true)
                && !str_starts_with($name, 'PEST_PARALLEL')
                && !str_starts_with($name, 'GIT_'),
            ARRAY_FILTER_USE_KEY,
        );
    }

    private function makeDirectory(
        string $path,
    ): void {
        if (
            !is_dir($path)
            && !mkdir($path, 0700, true)
            && !is_dir($path)
        ) {
            throw new RuntimeException("Could not create directory $path");
        }
    }
}
