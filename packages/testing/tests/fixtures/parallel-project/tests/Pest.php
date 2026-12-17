<?php

declare(strict_types=1);

use Marko\Database\Config\DatabaseConfig;
use Marko\Testing\Database\RefreshDatabase;
use Marko\Testing\Database\TestDatabase;

// The database project is built by the parent test, which passes its path in this variable.
RefreshDatabase::perTest((string) getenv('MARKO_PARALLEL_FIXTURE_BASE'))->in('Feature');

/**
 * Write the TEST_TOKEN of this worker and the database it got into the records directory of the
 * parent test, then wait until a second worker has done the same. Without the wait, one worker
 * could run both specs before the other one starts, and the parent would see only one database.
 */
function recordWorkerDatabase(
    TestDatabase $database,
): void {
    $records = (string) getenv('MARKO_PARALLEL_FIXTURE_RECORDS');
    $record = [
        'token' => (string) getenv('TEST_TOKEN'),
        'database' => $database->application()->container->get(DatabaseConfig::class)->database,
    ];

    // Written under another name and renamed, so the other worker never reads half a file.
    $name = $records . '/' . bin2hex(random_bytes(4));
    file_put_contents("$name.tmp", json_encode($record, JSON_THROW_ON_ERROR));
    rename("$name.tmp", "$name.json");

    $deadline = microtime(true) + 30;

    while (microtime(true) < $deadline) {
        $tokens = array_map(
            fn (string $file): string => json_decode(
                (string) file_get_contents($file),
                true,
                flags: JSON_THROW_ON_ERROR,
            )['token'],
            glob("$records/*.json") ?: [],
        );

        if (count(array_unique($tokens)) >= 2) {
            return;
        }

        usleep(50_000);
    }
}
