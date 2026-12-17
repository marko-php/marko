<?php

declare(strict_types=1);

namespace Marko\DevServer\Process;

use ValueError;

class PidFile
{
    private string $filePath;

    public function __construct(
        string $projectRoot,
    ) {
        $this->filePath = $projectRoot . '/.marko/dev.json';
    }

    /**
     * Write process entries to the PID file.
     *
     * @param array<ProcessEntry> $entries
     */
    public function write(
        array $entries,
    ): void {
        $dir = dirname($this->filePath);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $data = array_map(fn (ProcessEntry $e) => [
            'name' => $e->name,
            'pid' => $e->pid,
            'command' => $e->command,
            'port' => $e->port,
            'startedAt' => $e->startedAt,
            'host' => $e->host,
            'log' => $e->log,
        ], $entries);

        file_put_contents($this->filePath, json_encode(['processes' => $data], JSON_PRETTY_PRINT));
    }

    /**
     * Read process entries from the PID file.
     *
     * @return array<ProcessEntry>
     */
    public function read(): array
    {
        if (!file_exists($this->filePath)) {
            return [];
        }

        $content = file_get_contents($this->filePath);
        $data = json_decode($content, true);

        if (
            !is_array($data)
            || !isset($data['processes'])
        ) {
            return [];
        }

        return array_map(fn (array $p) => new ProcessEntry(
            name: $p['name'],
            pid: $p['pid'],
            command: $p['command'],
            port: $p['port'],
            startedAt: $p['startedAt'],
            // PID files written before the host was recorded have no host key
            host: $p['host'] ?? null,
            // ... and so have those written before the log was recorded
            log: $p['log'] ?? null,
        ), $data['processes']);
    }

    /**
     * Remove the PID file.
     */
    public function clear(): void
    {
        if (file_exists($this->filePath)) {
            unlink($this->filePath);
        }
    }

    /**
     * Check if a process is still running.
     */
    public function isRunning(
        int $pid,
    ): bool {
        if ($pid <= 1) {
            return false;
        }

        // Use posix_kill with signal 0 to check if process exists
        if (function_exists('posix_kill')) {
            // Check individual process first, then process group
            return $this->sendSignal($pid, 0)
                || $this->isProcessGroupRunning($pid);
        }

        // Fallback: check /proc on Linux
        return file_exists('/proc/' . $pid);
    }

    /**
     * Check if any process in the process group is still running.
     *
     * This catches cases where a wrapper (e.g. npx) exits but its child
     * process is still alive in the same process group.
     */
    public function isProcessGroupRunning(
        int $pgid,
    ): bool {
        if (
            $pgid <= 1
            || !function_exists('posix_kill')
        ) {
            return false;
        }

        // Signal 0 to negative PID checks the entire process group
        return $this->sendSignal(-$pgid, 0);
    }

    /**
     * Whether a stored pid is a process group devserver started.
     *
     * A detached process leads its own group before its pid is stored. The pid therefore either still leads
     * that group, or has exited while the group lives on (a wrapper such as npx). A pid that is alive but
     * leads no group of its own was reused by an unrelated process.
     */
    public function ownsProcessGroup(
        int $pid,
    ): bool {
        if ($pid <= 1) {
            return false;
        }

        if ($this->sendSignal($pid, 0)) {
            return $this->processGroupOf($pid) === $pid;
        }

        return $this->isProcessGroupRunning($pid);
    }

    /**
     * Kill all processes in a process group devserver started.
     */
    public function killProcessGroup(
        int $pgid,
    ): void {
        if (!$this->ownsProcessGroup($pgid)) {
            return;
        }

        $this->sendSignal(-$pgid, 15); // SIGTERM to entire group
    }

    /**
     * Send a signal to a process, or to a process group when the target is negative.
     *
     * The single place PidFile signals anything, so tests can record signals instead of delivering them.
     */
    protected function sendSignal(
        int $target,
        int $signal,
    ): bool {
        if (!function_exists('posix_kill')) {
            return false;
        }

        try {
            return @posix_kill($target, $signal);
        } catch (ValueError) {
            return false;
        }
    }

    /**
     * The process group id of a process, or false when the process does not exist.
     */
    protected function processGroupOf(
        int $pid,
    ): int|false {
        try {
            return @posix_getpgid($pid);
        } catch (ValueError) {
            return false;
        }
    }
}
