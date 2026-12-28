<?php

declare(strict_types=1);

namespace Marko\Tools\ApiCheck;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use StreamErrorMode;
use StreamException;
use UnexpectedValueException;

/**
 * Reads commits of one git repository. Git is started with an argument array, never through a shell.
 */
readonly class GitRepository
{
    /** Anchored: a `src` directory deeper down, such as a test fixture, is not part of a package's API. */
    private const string SOURCE_PATTERN = '#^packages/[^/]+/src/.+\.php$#D';

    private function __construct(
        private string $directory,
    ) {}

    /**
     * The repository a directory belongs to. Every git command runs from its root, so paths mean the same everywhere.
     *
     * @throws ApiCheckException
     */
    public static function containing(
        string $directory,
    ): self {
        try {
            return new self(trim(new self($directory)->run(['rev-parse', '--show-toplevel'])));
        } catch (RuntimeException $exception) {
            // Git says so itself. Anything else, such as "dubious ownership", has to be shown.
            $message = str_contains($exception->getMessage(), 'not a git repository')
                ? "$directory is not inside a git repository"
                : "Git could not read the repository at $directory: {$exception->getMessage()}";

            throw new ApiCheckException($message, 0, $exception);
        }
    }

    /**
     * The hash of the commit a ref names. A ref that starts with `-` is never read as an option.
     *
     * @throws ApiCheckException
     */
    public function commit(
        string $ref,
    ): string {
        try {
            return trim($this->run(['rev-parse', '--verify', '--quiet', '--end-of-options', $ref . '^{commit}']));
        } catch (GitFailure $failure) {
            throw new ApiCheckException("$ref is not a commit of this repository{$failure->reason()}", 0, $failure);
        }
    }

    /**
     * @throws ApiCheckException
     */
    public function mergeBase(
        string $first,
        string $second,
    ): string {
        try {
            return trim($this->run(['merge-base', $first, $second]));
        } catch (GitFailure $failure) {
            throw new ApiCheckException(
                "No merge base between $first and $second. The history may be too shallow: fetch more of it."
                    . $failure->reason(),
                0,
                $failure,
            );
        }
    }

    /**
     * The contents of the PHP files under `packages/*\/src` at a commit, keyed by path.
     *
     * @return array<string, string>
     * @throws RuntimeException
     */
    public function sources(
        string $commit,
    ): array {
        $paths = explode("\0", $this->run(['ls-tree', '-r', '-z', '--name-only', $commit, '--', 'packages']));

        return $this->contents($commit, $this->sourcePaths($paths));
    }

    /**
     * The same files read from disk, tracked or not.
     *
     * @return array<string, string>
     * @throws StreamException|UnexpectedValueException
     */
    public function workingTreeSources(): array
    {
        if (!is_dir("$this->directory/packages")) {
            return [];
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator("$this->directory/packages", FilesystemIterator::SKIP_DOTS),
        );
        $paths = [];

        foreach ($files as $file) {
            $paths[] = substr($file->getPathname(), strlen("$this->directory/"));
        }

        sort($paths);
        $contents = [];
        // A file that cannot be read throws, instead of warning and returning false.
        $context = stream_context_create(['stream' => ['error_mode' => StreamErrorMode::Exception]]);

        foreach ($this->sourcePaths($paths) as $path) {
            $contents[$path] = (string) file_get_contents("$this->directory/$path", false, $context);
        }

        return $contents;
    }

    /**
     * @param list<string> $paths
     *
     * @return list<string>
     */
    private function sourcePaths(
        array $paths,
    ): array {
        return array_values(preg_grep(self::SOURCE_PATTERN, $paths));
    }

    /**
     * Reads the files through one process, one at a time: sending every request before reading
     * would block once both pipes are full.
     *
     * @param list<string> $paths
     *
     * @return array<string, string>
     * @throws RuntimeException
     */
    private function contents(
        string $commit,
        array $paths,
    ): array {
        $process = proc_open(
            ['git', 'cat-file', '--batch'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w']],
            $pipes,
            $this->directory,
        );

        if (!is_resource($process)) {
            throw new RuntimeException('Could not start git cat-file');
        }

        $contents = [];

        try {
            foreach ($paths as $path) {
                fwrite($pipes[0], "$commit:$path\n");
                $header = rtrim((string) fgets($pipes[1]), "\n");

                if (preg_match('/^[0-9a-f]+ blob (\d+)$/', $header, $matches) !== 1) {
                    throw new RuntimeException("git cat-file could not read $commit:$path: $header");
                }

                $size = (int) $matches[1];
                // The content is followed by one newline.
                $content = (string) stream_get_contents($pipes[1], $size + 1);

                if (strlen($content) !== $size + 1) {
                    throw new RuntimeException(
                        "git cat-file sent only part of $commit:$path, which it announced as of $size bytes",
                    );
                }

                $contents[$path] = substr($content, 0, $size);
            }
        } finally {
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($process);
        }

        return $contents;
    }

    /**
     * @param list<string> $arguments
     * @throws RuntimeException
     */
    private function run(
        array $arguments,
    ): string {
        // The error stream goes to a file, so git never waits on a full pipe while the output is read.
        $errorFile = tmpfile();

        if ($errorFile === false) {
            throw new GitFailure($arguments, 'Could not create a temporary file for the errors of git');
        }

        $process = proc_open(
            ['git', ...$arguments],
            [1 => ['pipe', 'w'], 2 => $errorFile],
            $pipes,
            $this->directory,
        );

        if (!is_resource($process)) {
            throw new GitFailure($arguments, 'Could not start git');
        }

        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exitCode = proc_close($process);

        rewind($errorFile);
        $error = (string) stream_get_contents($errorFile);
        fclose($errorFile);

        if ($exitCode !== 0) {
            throw new GitFailure($arguments, trim($error));
        }

        return $output;
    }
}
