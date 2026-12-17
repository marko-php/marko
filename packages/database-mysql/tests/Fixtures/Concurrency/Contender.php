<?php

declare(strict_types=1);

namespace Marko\Database\MySql\Tests\Fixtures\Concurrency;

use Marko\Database\MySql\Connection\MySqlConnection;
use RuntimeException;
use Throwable;

/**
 * A second session in its own process (one PHP process can only wait on one connection at a time), used to
 * build a deadlock against a real server. It runs deadlock-contender.php.
 */
class Contender
{
    /**
     * InnoDB refreshes INNODB_TRX only after 100 ms without a read, so polling faster keeps a stale answer alive.
     */
    private const int POLL_MICROSECONDS = 150_000;

    /**
     * Start the contender: it runs $first in a transaction, then, once released, waits for the lock $second
     * needs. Returns once the contender is blocked on that lock.
     *
     * @return array{process: resource, pipes: array<int, resource>}
     * @throws RuntimeException
     */
    public static function start(
        MySqlConnection $observer,
        string $first,
        string $second,
        float $timeoutSeconds = 10.0,
    ): array {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/deadlock-contender.php', $first, $second],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        if (!is_resource($process)) {
            throw new RuntimeException('Could not start the contender process');
        }

        try {
            $locked = trim((string) fgets($pipes[1]));

            if (preg_match('/^locked (\d+)$/', $locked, $matches) !== 1) {
                throw new RuntimeException('Contender failed: ' . $locked . stream_get_contents($pipes[2]));
            }

            $sessionId = (int) $matches[1];

            fwrite($pipes[0], "go\n");
            fflush($pipes[0]);

            $deadline = microtime(true) + $timeoutSeconds;

            while ((int) $observer->query(
                'SELECT COUNT(*) AS waiting FROM information_schema.INNODB_TRX '
                . "WHERE trx_mysql_thread_id = ? AND trx_state = 'LOCK WAIT'",
                [$sessionId],
            )[0]['waiting'] === 0) {
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('Timed out waiting for the contender session to block');
                }

                usleep(self::POLL_MICROSECONDS);
            }
        } catch (Throwable $e) {
            self::end($process, $pipes);

            throw $e;
        }

        return ['process' => $process, 'pipes' => $pipes];
    }

    /**
     * Wait for the contender to finish and return what it printed: "committed", or the class of the
     * exception that stopped it.
     *
     * @param array{process: resource, pipes: array<int, resource>} $contender
     * @throws RuntimeException
     */
    public static function finish(
        array $contender,
    ): string {
        $output = trim((string) stream_get_contents($contender['pipes'][1]));
        $errors = (string) stream_get_contents($contender['pipes'][2]);

        foreach ($contender['pipes'] as $pipe) {
            fclose($pipe);
        }

        proc_close($contender['process']);

        if ($errors !== '') {
            throw new RuntimeException("Contender failed: $errors");
        }

        return $output;
    }

    /**
     * Kill the contender process, so it does not outlive a start() that gave up.
     *
     * @param resource $process
     * @param array<int, resource> $pipes
     */
    private static function end(
        mixed $process,
        array $pipes,
    ): void {
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }

        proc_terminate($process, 9);
        proc_close($process);
    }
}
