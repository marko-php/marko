<?php

declare(strict_types=1);

namespace Marko\Process;

use Marko\Core\Support\ErrorCapture;
use Marko\Process\Exceptions\ProcessException;

/**
 * The pipes of one running command: writes its input and collects its output, all without blocking.
 *
 * @internal
 */
class ProcessPipes
{
    private const int CHUNK_SIZE = 65536;

    private const int IDLE_SLEEP_MICROSECONDS = 10_000;

    /** What drain() takes from each pipe at most, so that a background process that never stops writing cannot keep it going */
    private const int DRAIN_LIMIT = 1048576;

    public private(set) string $stdout = '';

    public private(set) string $stderr = '';

    private int $inputOffset = 0;

    /** @var array<int, resource> The output pipes that have not reached end of file, indexed by descriptor */
    private array $outputs;

    /** @var resource|null */
    private mixed $stdin;

    /**
     * @param array<int, resource> $pipes The pipes proc_open() returned, indexed by descriptor
     */
    public function __construct(
        array $pipes,
        private readonly ?string $input,
    ) {
        $this->stdin = $pipes[0] ?? null;
        $this->outputs = [1 => $pipes[1], 2 => $pipes[2]];

        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }
    }

    /**
     * Wait up to the given time for a pipe to be ready, then move what it can.
     *
     * @throws ProcessException
     */
    public function pump(
        int $waitMicroseconds,
    ): void {
        $read = $this->outputs;
        $write = $this->stdin === null ? [] : [$this->stdin];
        $except = null;

        // stream_select() throws a ValueError for no streams at all, which is the case when every pipe is at end of
        // file and the command still runs.
        if (
            $read === []
            && $write === []
        ) {
            usleep(self::IDLE_SLEEP_MICROSECONDS);

            return;
        }

        $ready = ErrorCapture::run(
            $reason,
            function () use (&$read, &$write, &$except, $waitMicroseconds): int|false {
                return stream_select($read, $write, $except, 0, $waitMicroseconds);
            },
        );

        if ($ready === false) {
            // [4] is EINTR: a signal arrived, which queue workers get all the time. Nothing is ready then, so go on.
            if (str_contains((string) $reason, '[4]')) {
                return;
            }

            throw ProcessException::waitFailed((string) $reason);
        }

        foreach ($read as $descriptor => $pipe) {
            $this->read($descriptor, $pipe, self::CHUNK_SIZE);
        }

        if ($write !== []) {
            $this->write();
        }
    }

    /**
     * Take what is left in the output pipes, after the command has exited, and close stdin.
     */
    public function drain(): void
    {
        foreach ($this->outputs as $descriptor => $pipe) {
            $this->read($descriptor, $pipe, self::DRAIN_LIMIT);
        }

        $this->closeInput();
    }

    public function close(): void
    {
        foreach ([...$this->outputs, $this->stdin] as $pipe) {
            if ($pipe !== null) {
                fclose($pipe);
            }
        }

        $this->outputs = [];
        $this->stdin = null;
    }

    /**
     * @param resource $pipe
     */
    private function read(
        int $descriptor,
        mixed $pipe,
        int $limit,
    ): void {
        $taken = 0;

        do {
            $chunk = (string) fread($pipe, self::CHUNK_SIZE);
            $taken += strlen($chunk);

            if ($descriptor === 1) {
                $this->stdout .= $chunk;
            } else {
                $this->stderr .= $chunk;
            }
        } while (
            $chunk !== ''
            && $taken < $limit
        );

        if (feof($pipe)) {
            fclose($pipe);
            unset($this->outputs[$descriptor]);
        }
    }

    private function write(): void
    {
        $slice = substr((string) $this->input, $this->inputOffset, self::CHUNK_SIZE);
        // fwrite() returns false, with a broken pipe notice, when the command closed its stdin without reading
        // everything. That is the command's choice, not an error: stop writing. A result of 0 only means that the
        // pipe is full, so the slice is tried again after the next stream_select().
        $written = ErrorCapture::run($reason, fn (): int|false => fwrite($this->stdin, $slice));

        if ($written !== false) {
            $this->inputOffset += $written;
        }

        if (
            $written === false
            || $this->inputOffset >= strlen((string) $this->input)
        ) {
            $this->closeInput();
        }
    }

    private function closeInput(): void
    {
        if ($this->stdin !== null) {
            fclose($this->stdin);
            $this->stdin = null;
        }
    }
}
