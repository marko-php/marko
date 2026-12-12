<?php

declare(strict_types=1);

use Marko\Core\Path\ProjectPaths;
use Marko\Database\Config\DatabaseConfig;
use Marko\Database\Exceptions\ConfigurationException;

/**
 * A readwrite database array whose write node is the primary server and whose read node is a replica.
 *
 * @param array<string, mixed> $topLevel Extra top-level keys
 * @param array<string, mixed> $writeNode Overrides for the write node
 * @return array<string, mixed>
 */
function readWriteDatabaseArray(
    array $topLevel = [],
    array $writeNode = [],
): array {
    return [
        'driver' => 'readwrite',
        'connections' => [
            'write' => [
                'driver' => 'pgsql',
                'host' => 'primary.example.test',
                'port' => 5432,
                'database' => 'primary_db',
                'username' => 'writer',
                'password' => 'write-secret',
                ...$writeNode,
            ],
            'read' => [
                [
                    'driver' => 'pgsql',
                    'host' => 'replica.example.test',
                    'port' => 5433,
                    'database' => 'replica_db',
                    'username' => 'reader',
                    'password' => 'read-secret',
                ],
            ],
        ],
        ...$topLevel,
    ];
}

/**
 * Build a DatabaseConfig through the constructor, from a temporary config/database.php.
 *
 * @param array<string, mixed> $config
 */
function readWriteConfigFromFile(
    array $config,
): DatabaseConfig {
    $tempDir = sys_get_temp_dir() . '/marko_dbrw_' . bin2hex(random_bytes(8));
    mkdir($tempDir . '/config', recursive: true);
    file_put_contents($tempDir . '/config/database.php', '<?php return ' . var_export($config, true) . ';');

    try {
        return new DatabaseConfig(new ProjectPaths($tempDir));
    } finally {
        unlink($tempDir . '/config/database.php');
        rmdir($tempDir . '/config');
        rmdir($tempDir);
    }
}

describe('DatabaseConfig with the readwrite driver', function (): void {
    it('reads the connection settings of the write node for the readwrite driver', function (): void {
        $array = readWriteDatabaseArray();

        $fromFile = readWriteConfigFromFile($array);
        $fromArray = DatabaseConfig::fromArray($array);

        expect($fromFile)->toEqual($fromArray)
            ->and($fromFile->driver)->toBe('pgsql')
            ->and($fromFile->host)->toBe('primary.example.test')
            ->and($fromFile->port)->toBe(5432)
            ->and($fromFile->database)->toBe('primary_db')
            ->and($fromFile->username)->toBe('writer')
            ->and($fromFile->password)->toBe('write-secret');
    });

    it('keeps the top-level timezone and ignored indexes for the readwrite driver', function (): void {
        $nodeSettings = [
            'timezone' => 'Asia/Tokyo',
            'migrations' => ['ignore_indexes' => ['node_idx']],
        ];

        $topLevelSet = DatabaseConfig::fromArray(readWriteDatabaseArray(
            topLevel: ['timezone' => 'Europe/Paris', 'migrations' => ['ignore_indexes' => ['top_idx']]],
            writeNode: $nodeSettings,
        ));
        $topLevelUnset = DatabaseConfig::fromArray(readWriteDatabaseArray(writeNode: $nodeSettings));

        expect($topLevelSet->timezone->getName())->toBe('Europe/Paris')
            ->and($topLevelSet->ignoreIndexes)->toBe(['top_idx'])
            ->and($topLevelUnset->timezone->getName())->toBe('UTC')
            ->and($topLevelUnset->ignoreIndexes)->toBeEmpty();
    });

    it('names connections.write when the write node is missing', function (array $connections): void {
        $config = ['driver' => 'readwrite', ...$connections];

        expect(fn () => DatabaseConfig::fromArray($config))
            ->toThrow(ConfigurationException::class, "'connections.write' is missing");
    })->with([
        'no connections' => [[]],
        'connections is a string' => [['connections' => 'primary']],
        'no write key' => [['connections' => ['read' => []]]],
        'write is a string' => [['connections' => ['write' => 'primary']]],
        'write is empty' => [['connections' => ['write' => []]]],
    ]);

    it('names the missing key of an incomplete write node', function (string $key): void {
        $array = readWriteDatabaseArray();
        unset($array['connections']['write'][$key]);

        expect(fn () => DatabaseConfig::fromArray($array))
            ->toThrow(ConfigurationException::class, "'connections.write.$key' is missing");
    })->with(['driver', 'host', 'port', 'database', 'username', 'password']);

    it('rejects a write node that uses the readwrite driver itself', function (): void {
        $array = readWriteDatabaseArray(writeNode: ['driver' => 'readwrite']);

        expect(fn () => DatabaseConfig::fromArray($array))
            ->toThrow(ConfigurationException::class, "'connections.write' cannot use the 'readwrite' driver itself");
    });

    it('prefers the write node over the same keys at the top level', function (): void {
        $config = DatabaseConfig::fromArray(readWriteDatabaseArray(topLevel: [
            'host' => 'top.example.test',
            'port' => 1111,
            'database' => 'top_db',
            'username' => 'top_user',
            'password' => 'top-secret',
        ]));

        expect($config->host)->toBe('primary.example.test')
            ->and($config->port)->toBe(5432)
            ->and($config->database)->toBe('primary_db')
            ->and($config->username)->toBe('writer')
            ->and($config->password)->toBe('write-secret');
    });
});
