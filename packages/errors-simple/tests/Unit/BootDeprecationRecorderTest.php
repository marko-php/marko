<?php

declare(strict_types=1);

use Marko\Errors\ErrorReport;
use Marko\Errors\Severity;
use Marko\ErrorsSimple\BootDeprecationRecorder;
use Marko\ErrorsSimple\Tests\Fixtures\RecordingDeprecationLog;
use Psr\Clock\ClockInterface;

it('records the deprecations collected during boot through the deprecation log', function (): void {
    $now = new DateTimeImmutable('2026-12-24T10:00:00+00:00');
    $clock = $this->createStub(ClockInterface::class);
    $clock->method('now')->willReturn($now);
    $log = new RecordingDeprecationLog();

    new BootDeprecationRecorder($log, $clock)->record([
        ['level' => E_DEPRECATED, 'message' => 'Old key', 'file' => '/app/module.php', 'line' => 3],
        ['level' => E_USER_DEPRECATED, 'message' => 'Old API', 'file' => '/app/other.php', 'line' => 7],
    ]);

    $recorded = array_map(
        fn (ErrorReport $report): array => [
            $report->message,
            $report->file,
            $report->line,
            $report->severity,
            $report->timestamp,
            $report->throwable->getSeverity(),
        ],
        $log->recorded,
    );

    expect($recorded)->toBe([
        ['Old key', '/app/module.php', 3, Severity::Deprecated, $now, E_DEPRECATED],
        ['Old API', '/app/other.php', 7, Severity::Deprecated, $now, E_USER_DEPRECATED],
    ]);
});
