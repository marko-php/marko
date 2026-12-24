<?php

declare(strict_types=1);

namespace Marko\Debugbar\Storage;

use JsonException;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Path\ProjectPaths;
use Marko\Core\Support\ErrorCapture;
use Marko\Core\Support\StreamContext;
use Marko\Debugbar\Exceptions\DebugbarStorageException;
use StreamException;

class DebugbarStorage
{
    public function __construct(
        private readonly ConfigRepositoryInterface $config,
        private readonly ProjectPaths $paths,
    ) {}

    /**
     * @param array<string, mixed> $dataset
     *
     * @throws JsonException|DebugbarStorageException
     */
    public function put(
        array $dataset,
    ): void {
        $id = $dataset['id'] ?? null;

        if (
            ! is_string($id)
            || ! $this->validId($id)
        ) {
            return;
        }

        $directory = $this->directory();

        if (! is_dir($directory)) {
            try {
                $this->privately(
                    static fn (): bool => mkdir($directory, 0700, true, StreamContext::throwing()),
                );
            } catch (StreamException $e) {
                // Another request may have created the directory first.
                if (! is_dir($directory)) {
                    throw DebugbarStorageException::directoryNotCreatable(
                        directory: $directory,
                        reason: StreamContext::reason($e),
                        previous: $e,
                    );
                }
            }

            chmod($directory, 0700);
        }

        $this->write(
            $directory.'/'.$id.'.json',
            json_encode($dataset, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );

        $summary = is_array($dataset['summary'] ?? null)
            ? $this->stringKeyArray($dataset['summary'])
            : [];

        $storedAt = is_string($dataset['stored_at'] ?? null)
            ? $dataset['stored_at']
            : date(DATE_ATOM);

        $profilerUrl = is_string($dataset['profiler_url'] ?? null)
            ? $dataset['profiler_url']
            : '/_debugbar/'.$id;

        $this->write(
            $directory.'/'.$id.'.summary.json',
            json_encode(
                [
                    'id' => $id,
                    'stored_at' => $storedAt,
                    'profiler_url' => $profilerUrl,
                    'summary' => $summary,
                ],
                JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            ),
        );

        $this->prune();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(
        string $id,
    ): ?array {
        if (! $this->validId($id)) {
            return null;
        }

        $file = $this->directory().'/'.$id.'.json';

        if (! is_file($file)) {
            return null;
        }

        try {
            $decoded = json_decode(
                (string) file_get_contents($file, context: StreamContext::silent()),
                true,
                flags: JSON_THROW_ON_ERROR,
            );
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) ? $this->stringKeyArray($decoded) : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        $files = glob($this->directory().'/*.summary.json') ?: [];
        $items = [];

        foreach ($files as $file) {
            if (! is_file($file)) {
                continue;
            }

            $id = basename($file, '.summary.json');

            if (! $this->validId($id)) {
                continue;
            }

            try {
                $meta = json_decode(
                    (string) file_get_contents($file, context: StreamContext::silent()),
                    true,
                    flags: JSON_THROW_ON_ERROR,
                );
            } catch (JsonException) {
                continue;
            }

            if (! is_array($meta)) {
                continue;
            }

            $summary = is_array($meta['summary'] ?? null)
                ? $this->stringKeyArray($meta['summary'])
                : [];

            $mtime = (int) filemtime($file);

            $items[] = [
                'id' => $id,
                'stored_at' => $this->stringValue(
                    $meta['stored_at'] ?? null,
                    date(DATE_ATOM, $mtime),
                ),
                'profiler_url' => $this->stringValue($meta['profiler_url'] ?? null, '/_debugbar/'.$id),
                'summary' => $summary,
                'mtime' => $mtime,
            ];
        }

        usort(
            $items,
            static fn (array $left, array $right): int => $right['mtime'] <=> $left['mtime'],
        );

        return $items;
    }

    public function clear(): int
    {
        $directory = $this->directory();
        $deleted = 0;

        foreach (glob($directory.'/*.summary.json') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file, StreamContext::silent());
            }
        }

        foreach (glob($directory.'/*.json') ?: [] as $file) {
            if (str_ends_with($file, '.summary.json')) {
                continue;
            }

            if (
                is_file($file)
                && unlink($file, StreamContext::silent())
            ) {
                $deleted++;
            }
        }

        return $deleted;
    }

    public function directory(): string
    {
        $path = $this->configString('debugbar.storage.path', 'storage/debugbar');

        return rtrim($this->paths->resolve($path), '/');
    }

    /**
     * Profiles hold request headers, queries and logs, so they are readable by the owner only.
     *
     * @throws DebugbarStorageException
     */
    private function write(
        string $file,
        string $contents,
    ): void {
        try {
            // A short write (full disk) also raises a plain warning no stream context stops.
            $written = ErrorCapture::run(
                $warning,
                fn (): int|false => $this->privately(
                    static fn (): int|false => file_put_contents(
                        $file,
                        $contents,
                        LOCK_EX,
                        StreamContext::throwing(),
                    ),
                ),
            );
        } catch (StreamException $e) {
            throw DebugbarStorageException::fileNotWritable(
                file: $file,
                reason: StreamContext::reason($e),
                previous: $e,
            );
        }

        if ($written === false) {
            throw DebugbarStorageException::fileNotWritable(
                file: $file,
                reason: StreamContext::lastReason() ?? $warning,
            );
        }

        chmod($file, 0600);
    }

    /**
     * Run a filesystem call under a 0077 umask so new files and directories are never
     * briefly group- or world-readable before their mode is tightened.
     */
    private function privately(
        callable $operation,
    ): mixed {
        $previous = umask(0077);

        try {
            return $operation();
        } finally {
            umask($previous);
        }
    }

    private function prune(): void
    {
        $maxFiles = $this->configInt('debugbar.storage.max_files', 100);

        if ($maxFiles < 1) {
            return;
        }

        $directory = $this->directory();
        $allJson = glob($directory.'/*.json') ?: [];

        $files = array_values(array_filter(
            $allJson,
            static fn (string $f): bool => ! str_ends_with($f, '.summary.json'),
        ));

        if (count($files) <= $maxFiles) {
            return;
        }

        usort(
            $files,
            static fn (string $left, string $right): int => (int) filemtime($right) <=> (int) filemtime($left),
        );

        foreach (array_slice($files, $maxFiles) as $file) {
            if (is_file($file)) {
                unlink($file, StreamContext::silent());
            }

            $summaryFile = $directory.'/'.basename($file, '.json').'.summary.json';

            if (is_file($summaryFile)) {
                unlink($summaryFile, StreamContext::silent());
            }
        }
    }

    private function validId(
        string $id,
    ): bool {
        return preg_match('/^[a-f0-9]{12,40}$/', $id) === 1;
    }

    private function configString(
        string $key,
        string $default,
    ): string {
        if (! $this->config->has($key)) {
            return $default;
        }

        $value = $this->config->get($key);

        return is_scalar($value) ? (string) $value : $default;
    }

    private function configInt(
        string $key,
        int $default,
    ): int {
        if (! $this->config->has($key)) {
            return $default;
        }

        $value = $this->config->get($key);

        if (is_int($value)) {
            return $value;
        }

        if (
            is_string($value)
            && is_numeric($value)
        ) {
            return (int) $value;
        }

        return $default;
    }

    private function stringValue(
        mixed $value,
        string $default,
    ): string {
        if (is_string($value)) {
            return $value;
        }

        if (
            is_int($value)
            || is_float($value)
            || is_bool($value)
        ) {
            return (string) $value;
        }

        return $default;
    }

    /**
     * @param array<mixed> $value
     * @return array<string, mixed>
     */
    private function stringKeyArray(
        array $value,
    ): array {
        $result = [];

        foreach ($value as $key => $item) {
            if (! is_string($key)) {
                continue;
            }

            $result[$key] = $item;
        }

        return $result;
    }
}
