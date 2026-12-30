<?php

declare(strict_types=1);

/**
 * Runs `bin/docs-lint.php` as its own process, as `composer docs:lint` does.
 *
 * @return array{exitCode: int, output: string}
 */
function runDocsLint(
    string ...$arguments,
): array {
    $command = array_merge([PHP_BINARY, dirname(__DIR__, 3) . '/bin/docs-lint.php'], $arguments);
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return ['exitCode' => proc_close($process), 'output' => $output];
}
