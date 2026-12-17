<?php

declare(strict_types=1);

namespace Marko\Database\Sqlite\Tests\Testing;

use Marko\Core\Environment\AppEnvironment;
use Marko\Core\Support\StreamContext;
use Marko\Database\Config\DatabaseConfig;
use Marko\Database\Exceptions\DatabaseCreationException;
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

/**
 * A stream wrapper for sqliterace://<path> that maps to a real directory. Its mkdir() first makes the
 * directory for real, as a second parallel worker would just before, and then fails the way the first
 * worker's mkdir() does, with "File exists".
 */
class SqliteRaceStreamWrapper
{
    public static string $root = '';

    /** @var resource|null */
    public mixed $context = null;

    /** @var resource|null */
    private $handle = null;

    private static function real(
        string $url,
    ): string {
        return self::$root . '/' . substr($url, strlen('sqliterace://'));
    }

    /**
     * @return array<int|string, int>|false
     */
    public function url_stat(
        string $path,
        int $flags,
    ): array|false {
        $real = self::real($path);

        return file_exists($real)
            ? stat($real)
            : false;
    }

    public function mkdir(
        string $path,
        int $mode,
        int $options,
    ): bool {
        $real = self::real($path);

        mkdir($real, $mode, true);

        return mkdir($real, $mode, true, StreamContext::throwing());
    }

    public function stream_open(
        string $path,
        string $mode,
        int $options,
        ?string &$openedPath,
    ): bool {
        $this->handle = fopen(self::real($path), $mode);

        return $this->handle !== false;
    }

    public function stream_write(
        string $data,
    ): int {
        return (int) fwrite($this->handle, $data);
    }

    public function stream_close(): void
    {
        fclose($this->handle);
    }

    public function stream_flush(): bool
    {
        return fflush($this->handle);
    }
}

describe('SqliteDatabaseCreator', function (): void {
    it('creates the file when another worker creates the directory first', function (): void {
        $root = sys_get_temp_dir() . '/marko-sqlite-race-' . bin2hex(random_bytes(8));
        mkdir($root);
        SqliteRaceStreamWrapper::$root = $root;
        stream_wrapper_register('sqliterace', SqliteRaceStreamWrapper::class);
        $creator = new SqliteDatabaseCreator(new AppEnvironment(['APP_ENV' => 'testing']));

        try {
            // fromArray() takes only paths it can resolve, and a stream URL is not one of them.
            $created = $creator->createIfMissing(
                sqliteCreatorConfig($root . '/app.sqlite')->withDatabase('sqliterace://storage/app.sqlite'),
            );

            expect($created)->toBeTrue()
                ->and(is_file($root . '/storage/app.sqlite'))->toBeTrue();
        } finally {
            stream_wrapper_unregister('sqliterace');

            if (is_file($root . '/storage/app.sqlite')) {
                unlink($root . '/storage/app.sqlite');
            }

            if (is_dir($root . '/storage')) {
                rmdir($root . '/storage');
            }

            rmdir($root);
        }
    });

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

    it('reports the reason when the directory cannot be created', function (): void {
        $blocker = sys_get_temp_dir() . '/marko-sqlite-blocker-' . bin2hex(random_bytes(8));
        touch($blocker);
        $creator = new SqliteDatabaseCreator(new AppEnvironment(['APP_ENV' => 'testing']));

        try {
            expect(fn () => $creator->createIfMissing(sqliteCreatorConfig($blocker . '/nested/app.sqlite')))
                ->toThrow(DatabaseCreationException::class, 'Not a directory');
        } finally {
            unlink($blocker);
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
