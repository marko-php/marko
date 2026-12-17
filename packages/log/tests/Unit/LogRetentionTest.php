<?php

declare(strict_types=1);

use Marko\Log\Exceptions\LogWriteException;
use Marko\Log\LogRetention;
use Marko\Testing\Fake\FakeClock;

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir() . '/marko_log_retention_' . bin2hex(random_bytes(8));
    mkdir($this->directory, 0755, true);
});

afterEach(function (): void {
    array_map(unlink(?), glob($this->directory . '/*.log'));
    rmdir($this->directory);
});

it('expires a file older than the retention days', function (int $ageInSeconds, bool $expected): void {
    $clock = new FakeClock('2026-01-21 12:00:00 UTC');
    $file = $this->directory . '/app.log';
    touch($file, $clock->now()->getTimestamp() - $ageInSeconds);

    expect(new LogRetention(3, $clock)->isExpired($file))->toBe($expected);
})->with([
    'one second older than the boundary' => [3 * 86400 + 1, true],
    'exactly the boundary' => [3 * 86400, false],
    'one second newer than the boundary' => [3 * 86400 - 1, false],
    'brand new' => [0, false],
]);

it('never expires a file when the retention is below 1 day', function (int $days): void {
    $clock = new FakeClock('2026-01-21 12:00:00 UTC');
    $file = $this->directory . '/app.log';
    touch($file, $clock->now()->getTimestamp() - 5 * 365 * 86400);

    expect(new LogRetention($days, $clock)->isExpired($file))->toBeFalse();
})->with([
    'zero' => 0,
    'negative' => -1,
]);

it('does not expire a file that no longer exists', function (): void {
    $warnings = [];
    set_error_handler(function (int $errno, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    try {
        $expired = new LogRetention(3, new FakeClock('2026-01-21 12:00:00 UTC'))->isExpired(
            $this->directory . '/gone.log',
        );
    } finally {
        restore_error_handler();
    }

    expect($expired)->toBeFalse()
        ->and($warnings)->toBeEmpty();
});

it('deletes a log file', function (): void {
    $file = $this->directory . '/app.log';
    touch($file);

    $deleted = new LogRetention(3, new FakeClock('2026-01-21 12:00:00 UTC'))->delete($file);

    expect($deleted)->toBeTrue()
        ->and(file_exists($file))->toBeFalse();
});

it('says when a file is already gone', function (): void {
    $warnings = [];
    set_error_handler(function (int $errno, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    try {
        $deleted = new LogRetention(3, new FakeClock('2026-01-21 12:00:00 UTC'))->delete(
            $this->directory . '/gone.log',
        );
    } finally {
        restore_error_handler();
    }

    expect($deleted)->toBeFalse()
        ->and($warnings)->toBeEmpty();
});

it('throws when a file cannot be deleted', function (): void {
    $blocker = $this->directory . '/blocked.log';
    mkdir($blocker);
    $warnings = [];
    set_error_handler(function (int $errno, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    try {
        new LogRetention(3, new FakeClock('2026-01-21 12:00:00 UTC'))->delete($blocker);
        $thrown = null;
    } catch (LogWriteException $e) {
        $thrown = $e;
    } finally {
        restore_error_handler();
        rmdir($blocker);
    }

    expect($thrown)->toBeInstanceOf(LogWriteException::class)
        ->and($thrown->getContext())->toContain($blocker)
        ->toMatch('/Reason: \S+/')
        ->and($thrown->getPrevious())->toBeInstanceOf(StreamException::class)
        ->and($warnings)->toBeEmpty();
});
