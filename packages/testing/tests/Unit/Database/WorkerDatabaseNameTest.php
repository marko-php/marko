<?php

declare(strict_types=1);

use Marko\Testing\Database\WorkerDatabaseName;

describe('WorkerDatabaseName', function (): void {
    it('names the worker database after the configured one and the token', function (): void {
        expect(WorkerDatabaseName::of('app', 'pgsql', '3'))->toBe('app_test_3')
            ->and(WorkerDatabaseName::of('app', 'mysql', 'w_7'))->toBe('app_test_w_7');
    });

    it('keeps the names of two workers apart when the database name is too long', function (): void {
        $database = str_repeat('a', 70);

        $first = WorkerDatabaseName::of($database, 'pgsql', '1');
        $second = WorkerDatabaseName::of($database, 'pgsql', '2');

        expect($first)->not->toBe($second)
            ->and(strlen($first))->toBeLessThanOrEqual(63)
            ->and(strlen($second))->toBeLessThanOrEqual(63)
            ->and($first)->toEndWith('_test_1')
            ->and($second)->toEndWith('_test_2');
    });

    it('puts the token before the extension of a sqlite file and leaves in-memory databases alone', function (
        string $database,
        string $expected,
    ): void {
        expect(WorkerDatabaseName::of($database, 'sqlite', '3'))->toBe($expected);
    })->with([
        'file with extension' => ['storage/app.sqlite', 'storage/app_test_3.sqlite'],
        'file without extension' => ['/var/app', '/var/app_test_3'],
        'dot in a directory only' => ['/var/v1.2/app', '/var/v1.2/app_test_3'],
        'memory' => [':memory:', ':memory:'],
        'memory uri' => ['file::memory:?cache=shared', 'file::memory:?cache=shared'],
        'memory mode uri' => ['file:app?mode=memory&cache=shared', 'file:app?mode=memory&cache=shared'],
        'file uri' => ['file:/tmp/app.sqlite?mode=rwc', 'file:/tmp/app_test_3.sqlite?mode=rwc'],
        'file uri without query' => ['file:/tmp/app.sqlite', 'file:/tmp/app_test_3.sqlite'],
    ]);
});
