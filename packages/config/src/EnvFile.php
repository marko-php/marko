<?php

declare(strict_types=1);

namespace Marko\Config;

use Marko\Config\Exceptions\EnvFileException;
use Marko\Core\Environment\EnvironmentVariables;
use Marko\Core\Path\ProjectPaths;
use Marko\Core\Support\ErrorCapture;
use Marko\Core\Support\StreamContext;
use Random\RandomException;
use SensitiveParameter;
use StreamException;

/**
 * The one place in Marko that writes a secret to the project's .env.
 *
 * Parses the file the way Marko\Env\EnvLoader does, so a value written here is
 * read back unchanged.
 */
readonly class EnvFile
{
    /**
     * What a command that writes a secret says afterwards, because a changed
     * .env alone does not always change what the application reads.
     */
    public const array REMINDERS = [
        'A server that boots from a discovery cache refuses to start until the cache is rebuilt: run marko discovery:cache when it uses one.',
        'A variable that the server also sets itself (Docker env_file, for example) keeps its old value until that environment is recreated.',
    ];

    public function __construct(
        private ProjectPaths $projectPaths,
    ) {}

    public function path(): string
    {
        return $this->projectPaths->base . '/.env';
    }

    /**
     * @throws EnvFileException|RandomException
     */
    public function set(
        string $name,
        #[SensitiveParameter] string $value,
    ): void {
        $this->modify(
            fn (#[SensitiveParameter] string $contents): string => $this->withValue($contents, $name, $value),
        );
    }

    /**
     * Replaces a secret and keeps the old one first in the previous keys, in one write.
     *
     * @param callable(string): bool $accepts Whether a key is one the package can use
     *
     * @throws EnvFileException|RandomException
     */
    public function rotate(
        string $name,
        #[SensitiveParameter] string $value,
        string $previousName,
        callable $accepts,
    ): void {
        $this->modify(
            fn (#[SensitiveParameter] string $contents): string => $this->withRotation(
                $contents,
                $name,
                $value,
                $previousName,
                $accepts,
            ),
        );
    }

    /**
     * Locks, reads, changes and writes the file: the one path every change of
     * the .env goes through. The callback gets the file's content and returns
     * the new content. Content never appears in a trace: the callback's
     * parameter is a sensitive parameter.
     *
     * @param callable(string): string $change
     *
     * @throws EnvFileException|RandomException
     */
    private function modify(
        callable $change,
    ): void {
        $realPath = realpath($this->path());

        if ($realPath === false) {
            throw EnvFileException::unreadable(
                path: $this->path(),
                reason: 'the file does not exist or is a link to a missing file',
            );
        }

        // r+ refuses a file that is not writable, which rename() would replace anyway
        try {
            $handle = fopen($realPath, 'r+', context: StreamContext::throwing());
        } catch (StreamException $exception) {
            throw EnvFileException::notWritable(path: $this->path(), reason: StreamContext::reason($exception));
        }

        try {
            if (
                !flock($handle, LOCK_EX | LOCK_NB)
                || !$this->isCurrentFile($handle, $realPath)
            ) {
                throw EnvFileException::changedByAnotherProcess($this->path());
            }

            $this->replace($realPath, $change($this->readAll($handle)));
        } finally {
            // Closing the handle releases the lock, after the rename
            fclose($handle);
        }
    }

    /**
     * The other run replaces the file, so a lock on the old one protects nothing.
     *
     * @param resource $handle
     */
    private function isCurrentFile(
        mixed $handle,
        string $realPath,
    ): bool {
        clearstatcache(true, $realPath);

        $handleStat = fstat($handle);
        $pathStat = is_file($realPath) ? stat($realPath) : false;

        return $handleStat !== false
            && $pathStat !== false
            && $handleStat['ino'] === $pathStat['ino']
            && $handleStat['dev'] === $pathStat['dev'];
    }

    /**
     * Writes the new content to a temporary file next to the target and renames
     * it over the target, so the file is either the old or the new one.
     *
     * @throws EnvFileException|RandomException
     */
    private function replace(
        string $realPath,
        #[SensitiveParameter] string $contents,
    ): void {
        $temporaryPath = dirname($realPath) . '/.env.' . bin2hex(random_bytes(8)) . '.tmp';
        $previousUmask = umask(0077);

        try {
            $this->writeTempFile($this->path(), $temporaryPath, $contents);
        } catch (EnvFileException $exception) {
            unlink($temporaryPath, StreamContext::silent());

            throw $exception;
        } finally {
            umask($previousUmask);
        }

        $reason = $this->matchPermissions($realPath, $temporaryPath);

        if ($reason !== null) {
            unlink($temporaryPath, StreamContext::silent());

            throw EnvFileException::notWritable(path: $this->path(), reason: $reason);
        }

        try {
            rename($temporaryPath, $realPath, StreamContext::throwing());
        } catch (StreamException $exception) {
            unlink($temporaryPath, StreamContext::silent());

            throw EnvFileException::notWritable(path: $this->path(), reason: StreamContext::reason($exception));
        }
    }

    /**
     * Creates the temporary file and writes the content. Run under a 0077
     * umask, so the secrets in it are never readable by others.
     *
     * @throws EnvFileException
     */
    protected function writeTempFile(
        string $path,
        string $temporaryPath,
        #[SensitiveParameter] string $contents,
    ): void {
        try {
            $handle = fopen($temporaryPath, 'x', context: StreamContext::throwing());
        } catch (StreamException $exception) {
            throw EnvFileException::notWritable(path: $path, reason: StreamContext::reason($exception));
        }

        $isOnDisk = ErrorCapture::run(
            $reason,
            fn (): bool => fwrite($handle, $contents) === strlen($contents)
                && fflush($handle)
                && fsync($handle),
        );
        fclose($handle);

        if (!$isOnDisk) {
            throw EnvFileException::notWritable(
                path: $path,
                reason: $reason ?? 'the content was written only in part',
            );
        }
    }

    /**
     * Gives the temporary file the owner, group and mode of the original, in
     * this order, so the wrong group can never read it.
     *
     * @return ?string Why it was not possible, or null
     */
    private function matchPermissions(
        string $realPath,
        string $temporaryPath,
    ): ?string {
        $original = stat($realPath);
        $temporary = stat($temporaryPath);

        if (
            $original === false
            || $temporary === false
        ) {
            return 'the owner of the file could not be read';
        }

        $steps = [];

        if ($original['uid'] !== $temporary['uid']) {
            $steps[] = fn (): bool => chown($temporaryPath, $original['uid']);
        }

        if ($original['gid'] !== $temporary['gid']) {
            $steps[] = fn (): bool => chgrp($temporaryPath, $original['gid']);
        }

        $steps[] = fn (): bool => chmod($temporaryPath, $original['mode'] & 07777);

        foreach ($steps as $step) {
            if (!ErrorCapture::run($reason, $step)) {
                return $reason ?? 'unknown error';
            }
        }

        return null;
    }

    /**
     * @throws EnvFileException
     */
    private function withValue(
        #[SensitiveParameter] string $contents,
        string $name,
        #[SensitiveParameter] string $value,
    ): string {
        $current = $this->valueOf($contents, $name);

        if (
            $current !== null
            && $current !== ''
        ) {
            throw EnvFileException::alreadyHasValue($name);
        }

        $this->assertNotOverridden($name, $current);

        return $this->checked($this->assign($contents, $name, $value), [$name => $value]);
    }

    /**
     * @throws EnvFileException
     */
    private function withRotation(
        #[SensitiveParameter] string $contents,
        string $name,
        #[SensitiveParameter] string $value,
        string $previousName,
        callable $accepts,
    ): string {
        $old = $this->valueOf($contents, $name);

        if (
            $old === null
            || $old === ''
        ) {
            $this->assertNotOverridden($name, $old);

            return $this->checked($this->assign($contents, $name, $value), [$name => $value]);
        }

        if (!$accepts($old)) {
            throw EnvFileException::previousKeyNotAccepted(name: $name, previousName: $previousName);
        }

        if (
            str_contains($old, ',')
            || trim($old) !== $old
        ) {
            throw EnvFileException::previousKeyNotStorable(name: $name, previousName: $previousName);
        }

        $fileValue = $this->valueOf($contents, $previousName);

        $this->assertNotOverridden($name, $old);
        $this->assertNotOverridden($previousName, $fileValue);

        $previous = $fileValue ?? '';
        $items = $this->listItems($previous);
        $renewed = $this->assign($contents, $name, $value);

        if (in_array($old, $items, true)) {
            return $this->checked($renewed, [$name => $value]);
        }

        $newPrevious = $items === [] ? $old : $old . ',' . $previous;

        return $this->checked(
            $this->assign($renewed, $previousName, $newPrevious),
            [$name => $value, $previousName => $newPrevious],
        );
    }

    /**
     * Reads the new text back with the same parser, so a value that would be
     * read as something else (a list that starts and ends with a quote loses
     * both) is refused before anything is written.
     *
     * @param array<string, string> $expected
     *
     * @throws EnvFileException
     */
    private function checked(
        #[SensitiveParameter] string $contents,
        #[SensitiveParameter] array $expected,
    ): string {
        foreach ($expected as $name => $value) {
            if ($this->valueOf($contents, $name) !== $value) {
                throw EnvFileException::notReadBackUnchanged($name);
            }
        }

        return $contents;
    }

    /**
     * The items of a list variable, split the way Env::list() does.
     *
     * @return list<string>
     */
    private function listItems(
        #[SensitiveParameter] string $list,
    ): array {
        return array_values(array_filter(
            array_map(trim(?), explode(',', $list)),
            fn (string $item): bool => $item !== '',
        ));
    }

    /**
     * The parsed value of the first definition of a name, or null when there is none.
     */
    private function valueOf(
        #[SensitiveParameter] string $contents,
        string $name,
    ): ?string {
        $lines = explode("\n", $contents);
        $index = $this->indexOf($lines, $name);

        return $index === null ? null : $this->definedValue($lines[$index]);
    }

    /**
     * Gives a name a value: replaces the line of its first definition, or
     * appends a line.
     */
    private function assign(
        #[SensitiveParameter] string $contents,
        string $name,
        #[SensitiveParameter] string $value,
    ): string {
        $lines = explode("\n", $contents);
        $index = $this->indexOf($lines, $name);

        if ($index === null) {
            $separator = ($contents === '' || str_ends_with($contents, "\n"))
                ? ''
                : "\n";

            return $contents . $separator . $name . '=' . $value . "\n";
        }

        $comment = $this->splitValue($lines[$index])[1];
        $lineEnd = str_ends_with($lines[$index], "\r") ? "\r" : '';

        $lines[$index] = $name . '=' . $value . ($comment === '' ? $lineEnd : $comment);

        return implode("\n", $lines);
    }

    /**
     * @param list<string> $lines
     */
    private function indexOf(
        #[SensitiveParameter] array $lines,
        string $name,
    ): ?int {
        return array_find_key(
            $lines,
            fn (string $line): bool => $this->definedName($line) === $name,
        );
    }

    /**
     * EnvLoader never overwrites a real variable, so a key written to the file
     * would have no effect while the process holds a different value.
     *
     * @throws EnvFileException
     */
    private function assertNotOverridden(
        string $name,
        #[SensitiveParameter] ?string $fileValue,
    ): void {
        $processValue = EnvironmentVariables::read($name);

        if (
            $processValue !== null
            && $processValue !== $fileValue
        ) {
            throw EnvFileException::overriddenByEnvironment($name);
        }
    }

    /**
     * @param resource $handle
     *
     * @throws EnvFileException
     */
    private function readAll(
        mixed $handle,
    ): string {
        $contents = ErrorCapture::run($reason, fn (): string|false => stream_get_contents($handle));

        if ($contents === false) {
            throw EnvFileException::unreadable(path: $this->path(), reason: $reason ?? 'unknown error');
        }

        return $contents;
    }

    private function definedName(
        #[SensitiveParameter] string $line,
    ): ?string {
        if (
            str_starts_with(trim($line), '#')
            || !str_contains($line, '=')
        ) {
            return null;
        }

        return trim(explode('=', $line, 2)[0]);
    }

    private function definedValue(
        #[SensitiveParameter] string $line,
    ): string {
        return $this->splitValue($line)[0];
    }

    /**
     * Splits a line after its first "=" into the parsed value and the comment
     * with the whitespace before it (empty when there is none). Parses the way
     * Marko\Env\EnvLoader does:
     *
     * 1. A quote opens the value and a closing quote of the same kind is
     *    followed by whitespace and "#": the text between them is the value.
     * 2. Matching quotes surround the whole value: the text inside is the value.
     * 3. Otherwise a comment starts at the first "#" that follows whitespace.
     *
     * @return array{string, string}
     */
    private function splitValue(
        #[SensitiveParameter] string $line,
    ): array {
        $rawValue = explode('=', $line, 2)[1];

        if (preg_match('/^\\s*(["\'])(.*?)\\1(\\s+#.*)$/', $rawValue, $matches) === 1) {
            return [$matches[2], $matches[3]];
        }

        if (preg_match('/^(["\'])(.*)\\1$/', trim($rawValue), $matches) === 1) {
            return [$matches[2], ''];
        }

        if (preg_match('/^(.*?)(\\s+#.*)$/', $rawValue, $matches) === 1) {
            return [trim($matches[1]), $matches[2]];
        }

        return [trim($rawValue), ''];
    }
}
