<?php

declare(strict_types=1);

namespace Marko\Broadcasting\Amphp\Tests\Support;

use Revolt\EventLoop\Driver\StreamSelectDriver;
use RuntimeException;

/**
 * Runs an SSE server in a child PHP process whose event loop is forced onto stream_select() with
 * REVOLT_DRIVER. The loop driver cannot be swapped once a test process has used the loop, so the
 * child is the only way to reach the StreamSelectDriver branch on a PHP version that picks another.
 */
class StreamSelectServerProbe
{
    private const string DRIVER = StreamSelectDriver::class;

    private const float TIMEOUT = 60.0;

    private const array PARATEST_VARIABLES = ['PARATEST', 'TEST_TOKEN', 'UNIQUE_TEST_TOKEN'];

    /**
     * @return array{driver: string, streams: int, sockets: int, warnings: list<string>}
     * @throws RuntimeException When the child fails, times out or prints no JSON
     */
    public static function run(): array
    {
        $stderrPath = sys_get_temp_dir() . '/stream-select-probe-' . bin2hex(random_bytes(8));
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/stream-select-server.php'],
            [1 => ['pipe', 'w'], 2 => ['file', $stderrPath, 'w']],
            $pipes,
            null,
            self::environment(),
        );

        if ($process === false) {
            throw new RuntimeException('Could not start the stream_select child process');
        }

        $stdout = self::readUntilExit($process, $pipes[1], $stderrPath);
        $exitCode = proc_close($process);
        $stderr = self::takeStderr($stderrPath);

        $result = json_decode(trim($stdout), true);

        if (
            $exitCode !== 0
            || !is_array($result)
        ) {
            throw new RuntimeException(
                "The stream_select child exited with $exitCode.\nstdout: $stdout\nstderr: $stderr",
            );
        }

        return $result;
    }

    /**
     * @return array<string, string>
     */
    private static function environment(): array
    {
        $environment = array_filter(
            getenv(),
            fn (string $name): bool => !str_starts_with($name, 'PEST_PARALLEL')
                && !in_array($name, self::PARATEST_VARIABLES, true),
            ARRAY_FILTER_USE_KEY,
        );

        return [...$environment, 'REVOLT_DRIVER' => self::DRIVER];
    }

    /**
     * @param resource $process
     * @param resource $stdout
     * @throws RuntimeException When the child outlives the timeout
     */
    private static function readUntilExit(
        $process,
        $stdout,
        string $stderrPath,
    ): string {
        $output = '';
        $deadline = microtime(true) + self::TIMEOUT;

        while (!feof($stdout)) {
            if (microtime(true) > $deadline) {
                proc_terminate($process);
                proc_close($process);
                $stderr = self::takeStderr($stderrPath);

                throw new RuntimeException(
                    'The stream_select child did not finish in ' . self::TIMEOUT
                    . " seconds.\nstdout: $output\nstderr: $stderr",
                );
            }

            $read = [$stdout];
            $write = null;
            $except = null;

            if (stream_select($read, $write, $except, 1) > 0) {
                $output .= (string) fread($stdout, 8192);
            }
        }

        return $output;
    }

    private static function takeStderr(
        string $stderrPath,
    ): string {
        $stderr = (string) file_get_contents($stderrPath);
        unlink($stderrPath);

        return $stderr;
    }
}
