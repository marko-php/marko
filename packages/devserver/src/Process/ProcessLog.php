<?php

declare(strict_types=1);

namespace Marko\DevServer\Process;

use Marko\Core\Support\StreamContext;
use Marko\DevServer\Exceptions\DevServerException;
use StreamException;

readonly class ProcessLog
{
    private const int TAIL_BYTES = 8192;

    public function __construct(
        public string $path,
    ) {}

    /**
     * The log of a named process inside a directory.
     *
     * Process names come from config keys and can hold any character, so the file name is the
     * URL-encoded name: no path traversal, no two names sharing a file, plain names unchanged.
     */
    public static function in(
        string $directory,
        string $name,
    ): self {
        return new self(rtrim($directory, '/') . '/' . rawurlencode($name) . '.log');
    }

    /**
     * Where the supervisor of the process records the exit status of its command.
     */
    public function exitStatusPath(): string
    {
        return substr($this->path, 0, -strlen('.log')) . '.exit';
    }

    /**
     * The exit code the supervisor recorded, or null while the command runs or when none was recorded.
     */
    public function exitCode(): ?int
    {
        clearstatcache(true, $this->exitStatusPath());

        if (!is_file($this->exitStatusPath())) {
            return null;
        }

        $status = trim((string) file_get_contents($this->exitStatusPath(), context: StreamContext::silent()));

        return $status === '' ? null : (int) $status;
    }

    /**
     * Make the log directory, empty the log and forget the exit status of an earlier run.
     *
     * @throws DevServerException If the directory cannot be created or the log cannot be emptied
     */
    public function prepare(): void
    {
        try {
            if (!is_dir(dirname($this->path))) {
                mkdir(dirname($this->path), 0755, true, StreamContext::throwing());
            }

            file_put_contents($this->path, '', context: StreamContext::throwing());
            unlink($this->exitStatusPath(), StreamContext::silent());
        } catch (StreamException $exception) {
            throw DevServerException::logNotPrepared(
                path: $this->path,
                reason: StreamContext::reason($exception),
                previous: $exception,
            );
        }
    }

    /**
     * The last lines of the log, reading no more than its last 8 KB, cleaned for a terminal.
     *
     * @return list<string>
     */
    public function tail(
        int $lines = 10,
    ): array {
        if (!is_file($this->path)) {
            return [];
        }

        $size = filesize($this->path);
        $offset = max(0, $size - self::TAIL_BYTES);
        $contents = (string) file_get_contents(
            $this->path,
            offset: $offset,
            length: self::TAIL_BYTES,
            context: StreamContext::silent(),
        );
        $found = explode("\n", rtrim($contents, "\n"));

        if ($offset > 0) {
            // The read started somewhere inside a line, so its first line is incomplete
            array_shift($found);
        }

        return $contents === '' ? [] : array_map($this->sanitize(?), array_slice($found, -$lines));
    }

    /**
     * A log line that is safe to print to a terminal: no escape sequence and no control character but tab.
     */
    private function sanitize(
        string $line,
    ): string {
        $withoutSequences = (string) preg_replace(
            [
                '/\e\][^\x07\e]*(?:\x07|\e\\\\)?/', // OSC, such as a window title
                '/(?:\e\[|\xC2\x9B)[0-?]*[ -\/]*[@-~]?/', // CSI, such as colours and cursor moves
            ],
            '',
            $line,
        );

        return (string) preg_replace('/[\x00-\x08\x0A-\x1F\x7F]|\xC2[\x80-\x9F]/', '', $withoutSequences);
    }
}
