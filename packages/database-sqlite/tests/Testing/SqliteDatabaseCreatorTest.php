<?php

declare(strict_types=1);

namespace Marko\Database\Sqlite\Tests\Testing;

use Marko\Core\Environment\AppEnvironment;
use Marko\Database\Config\DatabaseConfig;
use Marko\Database\Sqlite\Testing\SqliteDatabaseCreator;

function sqliteCreatorConfig(
    string $database,
    bool $createIfMissing = true,
): DatabaseConfig {
    return DatabaseConfig::fromArray([
        'driver' => 'sqlite',
        'database' => $database,
        'sqlite' => ['create_if_missing' => $createIfMissing],
    ]);
}

describe('SqliteDatabaseCreator', function (): void {
    it('creates a missing SQLite file with its directory', function (): void {
        $directory = sys_get_temp_dir() . '/marko-sqlite-creator-' . bin2hex(random_bytes(8));
        $path = $directory . '/nested/app_test.sqlite';
        $creator = new SqliteDatabaseCreator(new AppEnvironment(['APP_ENV' => 'testing']));

        try {
            $created = $creator->createIfMissing(sqliteCreatorConfig($path, createIfMissing: false));
            $createdAgain = $creator->createIfMissing(sqliteCreatorConfig($path, createIfMissing: false));

            expect($created)->toBeTrue()
                ->and($createdAgain)->toBeFalse()
                ->and(is_file($path))->toBeTrue()
                ->and(filesize($path))->toBe(0);
        } finally {
            unlink($path);
            rmdir($directory . '/nested');
            rmdir($directory);
        }
    });

    it('treats an in-memory SQLite database as existing', function (): void {
        $creator = new SqliteDatabaseCreator(new AppEnvironment(['APP_ENV' => 'testing']));
        $uri = 'file:marko-creator-' . bin2hex(random_bytes(8)) . '?mode=memory&cache=shared';

        expect($creator->createIfMissing(sqliteCreatorConfig(':memory:')))->toBeFalse()
            ->and($creator->createIfMissing(sqliteCreatorConfig($uri)))->toBeFalse()
            ->and(file_exists($uri))->toBeFalse();
    });
});
