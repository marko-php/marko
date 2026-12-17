<?php

declare(strict_types=1);

namespace Marko\Database\Sqlite\Tests\Query;

use DateTimeImmutable;
use DateTimeZone;
use Marko\Core\Container\Container;
use Marko\Core\Support\StreamContext;
use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\Query\QueryBuilderInterface;
use Marko\Database\Sqlite\Query\SqliteQueryBuilder;
use Marko\Database\Sqlite\Query\SqliteQueryBuilderFactory;

describe('SqliteQueryBuilder timezone', function (): void {
    it(
        'formats dates in UTC with a bare-container factory, whatever config the current directory holds',
        function (): void {
            $directory = sys_get_temp_dir() . '/marko-timezone-' . bin2hex(random_bytes(8));
            $previousDirectory = getcwd();
            mkdir($directory . '/config', recursive: true, context: StreamContext::throwing());
            file_put_contents(
                $directory . '/config/database.php',
                "<?php return ['timezone' => 'Asia/Tokyo'];",
                context: StreamContext::throwing(),
            );
            chdir($directory);

            try {
                $bindings = [];
                $date = new DateTimeImmutable('2026-03-01 12:00:00', new DateTimeZone('UTC'));

                new SqliteQueryBuilderFactory(new SqliteRecordingConnection(), new Container())
                    ->create()
                    ->table('posts')
                    ->where('created_at', '>', $date)
                    ->compileSubquery($bindings);
            } finally {
                chdir($previousDirectory);
                unlink($directory . '/config/database.php', StreamContext::throwing());
                rmdir($directory . '/config', StreamContext::throwing());
                rmdir($directory, StreamContext::throwing());
            }

            expect($bindings)->toBe(['2026-03-01 12:00:00']);
        },
    );

    it('hands the configured timezone to every builder the factory creates', function (): void {
        $connection = new SqliteRecordingConnection();
        $timezoneConfig = DatabaseTimezoneConfig::fromName('Asia/Tokyo');
        $date = new DateTimeImmutable('2026-03-01 12:00:00', new DateTimeZone('UTC'));
        $factory = new SqliteQueryBuilderFactory($connection, new Container(), $timezoneConfig);
        $ownFactoryBuilder = new SqliteQueryBuilder($connection, databaseTimezoneConfig: $timezoneConfig);
        $bindings = [];

        $factory->create()->table('posts')->where('created_at', '>', $date)->compileSubquery($bindings);
        $factory->create()->table('posts')
            ->whereExists(fn (QueryBuilderInterface $query) => $query->table('tags')->where('added_at', '>', $date))
            ->compileSubquery($bindings);
        $ownFactoryBuilder->table('posts')
            ->whereExists(fn (QueryBuilderInterface $query) => $query->table('tags')->where('added_at', '>', $date))
            ->compileSubquery($bindings);

        expect($bindings)->toBe(['2026-03-01 21:00:00', '2026-03-01 21:00:00', '2026-03-01 21:00:00']);
    });
});
