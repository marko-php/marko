<?php

declare(strict_types=1);

use Marko\Core\Path\ProjectPaths;
use Marko\Errors\ErrorReport;
use Marko\Errors\Severity;
use Marko\ErrorsSimple\FileDeprecationLog;

const DEPRECATION_TIME = '2026-12-24T10:15:30+02:00';

function deprecationReport(
    string $message = 'foo() is deprecated',
    string $file = '/elsewhere/a.php',
    int $line = 1,
): ErrorReport {
    return ErrorReport::fromThrowable(
        new ErrorException($message, 0, E_USER_DEPRECATED, $file, $line),
        Severity::Deprecated,
        new DateTimeImmutable(DEPRECATION_TIME),
    );
}

function deprecationLogContents(
    string $root,
): string {
    return (string) file_get_contents($root . '/storage/deprecations.log');
}

function deprecationRemove(
    string $path,
): void {
    if (
        is_link($path)
        || is_file($path)
    ) {
        unlink($path);

        return;
    }

    if (!is_dir($path)) {
        return;
    }

    foreach (array_diff(scandir($path), ['.', '..']) as $name) {
        deprecationRemove($path . '/' . $name);
    }

    rmdir($path);
}

beforeEach(function (): void {
    $this->root = sys_get_temp_dir() . '/marko-deprecation-log-' . bin2hex(random_bytes(8));
    mkdir($this->root . '/storage', 0700, true);
});

afterEach(function (): void {
    deprecationRemove($this->root);
});

it('writes a deprecation to storage/deprecations.log with its time, message, file and line', function (): void {
    $log = new FileDeprecationLog(new ProjectPaths($this->root));

    $log->record(deprecationReport('foo() is deprecated', '/elsewhere/a.php', 12));

    expect(deprecationLogContents($this->root))
        ->toBe('[' . DEPRECATION_TIME . "] foo() is deprecated in /elsewhere/a.php:12\n");
});

it('writes the file relative to the project root when it is inside the project', function (): void {
    $log = new FileDeprecationLog(new ProjectPaths($this->root));

    $log->record(deprecationReport(file: $this->root . '/app/a.php'));
    $log->record(deprecationReport(file: $this->root . '2/b.php'));

    expect(deprecationLogContents($this->root))
        ->toBe(
            '[' . DEPRECATION_TIME . "] foo() is deprecated in app/a.php:1\n"
            . '[' . DEPRECATION_TIME . "] foo() is deprecated in {$this->root}2/b.php:1\n",
        );
});

it('writes the file relative to the project root when the root is a symlink', function (): void {
    mkdir($this->root . '/release/storage', 0700, true);
    symlink($this->root . '/release', $this->root . '/current');
    $log = new FileDeprecationLog(new ProjectPaths($this->root . '/current'));

    // PHP reports real paths
    $log->record(deprecationReport(file: realpath($this->root . '/release') . '/app/a.php'));

    expect(deprecationLogContents($this->root . '/release'))
        ->toBe('[' . DEPRECATION_TIME . "] foo() is deprecated in app/a.php:1\n");
});

it('writes a message with line breaks on one line', function (): void {
    $log = new FileDeprecationLog(new ProjectPaths($this->root));

    $log->record(deprecationReport("foo() is\r\n\tdeprecated\x00\x1b:\n[2026-01-01] forged"));

    expect(deprecationLogContents($this->root))
        ->toBe('[' . DEPRECATION_TIME . "] foo() is deprecated : [2026-01-01] forged in /elsewhere/a.php:1\n");
});

it('writes a deprecation only once in one process', function (): void {
    $log = new FileDeprecationLog(new ProjectPaths($this->root));

    $log->record(deprecationReport());
    // Emptied, so only the memory of the process can stop a second write
    file_put_contents($this->root . '/storage/deprecations.log', '');
    $log->record(deprecationReport());

    expect(deprecationLogContents($this->root))->toBe('');
});

it('does not write a deprecation that the file already has', function (): void {
    new FileDeprecationLog(new ProjectPaths($this->root))->record(deprecationReport());
    $written = deprecationLogContents($this->root);

    new FileDeprecationLog(new ProjectPaths($this->root))->record(deprecationReport());

    expect(deprecationLogContents($this->root))->toBe($written);
});

it('knows every entry of the file after its first deprecation', function (): void {
    $path = $this->root . '/storage/deprecations.log';
    $earlier = new FileDeprecationLog(new ProjectPaths($this->root));
    $earlier->record(deprecationReport('a() is deprecated'));
    $earlier->record(deprecationReport('b() is deprecated'));
    $log = new FileDeprecationLog(new ProjectPaths($this->root));

    $log->record(deprecationReport('a() is deprecated'));
    // Deleted, so only what was loaded with the first deprecation can stop a write
    unlink($path);
    $log->record(deprecationReport('b() is deprecated'));

    expect(is_file($path))->toBeFalse();
});

it('writes a deprecation whose text is the end of one the file already has', function (): void {
    $log = new FileDeprecationLog(new ProjectPaths($this->root));

    $log->record(deprecationReport('Bar::foo() is deprecated'));
    $log->record(deprecationReport('foo() is deprecated'));

    expect(deprecationLogContents($this->root))
        ->toBe(
            '[' . DEPRECATION_TIME . "] Bar::foo() is deprecated in /elsewhere/a.php:1\n"
            . '[' . DEPRECATION_TIME . "] foo() is deprecated in /elsewhere/a.php:1\n",
        );
});

it(
    'creates the storage directory so other users can enter it, and an owner-only file, when they are missing',
    function (): void {
        rmdir($this->root . '/storage');
        $log = new FileDeprecationLog(new ProjectPaths($this->root));
        // mkdir() is subject to the umask, so clear it to see the mode that was asked for
        $originalUmask = umask(0);

        try {
            $log->record(deprecationReport());
        } finally {
            umask($originalUmask);
        }

        clearstatcache();

        expect(fileperms($this->root . '/storage') & 0777)->toBe(0755)
            ->and(fileperms($this->root . '/storage/deprecations.log') & 0777)->toBe(0600);
    },
);

it('says once that the log is full after 1000 entries and writes no more', function (): void {
    $path = $this->root . '/storage/deprecations.log';
    $entries = implode('', array_map(
        fn (int $number): string => '[' . DEPRECATION_TIME . "] old $number in a.php:1\n",
        range(1, 1000),
    ));
    file_put_contents($path, $entries);
    $log = new FileDeprecationLog(new ProjectPaths($this->root));

    $log->record(deprecationReport('first over the cap'));
    $full = deprecationLogContents($this->root);
    $log->record(deprecationReport('second over the cap'));
    new FileDeprecationLog(new ProjectPaths($this->root))->record(deprecationReport('third over the cap'));

    expect(substr($full, strlen($entries)))
        ->toBe(
            '[' . DEPRECATION_TIME . '] The deprecation log is full (1000 entries), so later deprecations are '
            . "not recorded. Fix the listed ones and delete this file.\n",
        )
        ->and(deprecationLogContents($this->root))->toBe($full);
});

it('stops recording at once when the file it loads is already full', function (): void {
    $path = $this->root . '/storage/deprecations.log';
    $lines = array_map(
        fn (int $number): string => '[' . DEPRECATION_TIME . "] old $number in a.php:1\n",
        range(1, 1000),
    );
    $lines[] = '[' . DEPRECATION_TIME . "] The deprecation log is full (1000 entries).\n";
    file_put_contents($path, implode('', $lines));
    $log = new FileDeprecationLog(new ProjectPaths($this->root));

    // Known to the file, so only loading it can tell that it is full
    $log->record(deprecationReport('old 1', 'a.php'));
    unlink($path);
    $log->record(deprecationReport('a new one'));

    expect(is_file($path))->toBeFalse();
});

it('reports a failed write through error_log once without throwing', function (): void {
    rmdir($this->root . '/storage');
    file_put_contents($this->root . '/storage', 'not a directory');
    $originalLog = ini_get('error_log');
    ini_set('error_log', $this->root . '/php-error.log');
    $log = new FileDeprecationLog(new ProjectPaths($this->root));

    try {
        $log->record(deprecationReport('first'));
        $log->record(deprecationReport('second'));
        $reported = (string) file_get_contents($this->root . '/php-error.log');
        // A failed deprecation is not remembered as written, so a later attempt still writes it
        unlink($this->root . '/storage');
        $log->record(deprecationReport('first'));
    } finally {
        ini_set('error_log', (string) $originalLog);
    }

    expect(substr_count($reported, 'could not write the deprecation log'))->toBe(1)
        ->and($reported)->toContain("'$this->root/storage/deprecations.log': ")
        ->toContain('File exists')
        ->and(deprecationLogContents($this->root))->toContain('] first in ');
});
