<?php

declare(strict_types=1);

/*
 * Child process for FileEntryStorageTest. Prints "started", then reads one
 * entry through FileEntryStorage::read() and prints "MISS", or "HIT:" followed
 * by the entry's value.
 *
 * Usage: php read-worker.php <autoload> <cache-path> <signing-key> <key>
 */

use Marko\Cache\Config\CacheConfig;
use Marko\Cache\File\Storage\FileEntryStorage;
use Marko\Cache\File\Tests\Fixtures\EncryptionConfigs;
use Marko\Cache\Signer\CacheValueSigner;
use Marko\Core\Path\ProjectPaths;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;

[, $autoload, $cachePath, $signingKey, $key] = $argv;

require $autoload;

$config = new FakeConfigRepository([
    'cache.path' => $cachePath,
    'cache.default_ttl' => 3600,
    'cache.driver' => 'file',
]);

$storage = new FileEntryStorage(
    new CacheConfig($config, new ProjectPaths()),
    new FakeClock(),
    new CacheValueSigner(EncryptionConfigs::create(key: $signingKey)),
);

echo "started\n";
fflush(STDOUT);

$entry = $storage->read($key);

echo $entry === null ? 'MISS' : 'HIT:' . $entry['value'];
