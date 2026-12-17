<?php

declare(strict_types=1);

/*
 * Child process for FileEntryStorageTest. Waits until a shared start time, then
 * calls increment() on one key the given number of times and prints "done".
 *
 * Usage: php increment-worker.php <autoload> <cache-path> <signing-key> <key> <start-microtime> <times>
 */

use Marko\Cache\CacheOperations;
use Marko\Cache\Config\CacheConfig;
use Marko\Cache\File\Driver\FileCacheDriver;
use Marko\Cache\Signer\CacheValueSigner;
use Marko\Core\Path\ProjectPaths;
use Marko\Encryption\Config\EncryptionConfig;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Time\Duration;

[, $autoload, $cachePath, $signingKey, $key, $startAt, $times] = $argv;

require $autoload;

$driver = new FileCacheDriver(
    new CacheConfig(
        new FakeConfigRepository([
            'cache.path' => $cachePath,
            'cache.default_ttl' => 3600,
            'cache.driver' => 'file',
        ]),
        new ProjectPaths(),
    ),
    new FakeClock(),
    new CacheValueSigner(new EncryptionConfig(new FakeConfigRepository([
        'encryption.key' => $signingKey,
        'encryption.previous_keys' => [],
    ]))),
    new CacheOperations(),
);

while (microtime(true) < (float) $startAt) {
    usleep(100);
}

for ($i = 0; $i < (int) $times; $i++) {
    $driver->increment($key, Duration::fromSeconds(3600));
}

echo 'done';
