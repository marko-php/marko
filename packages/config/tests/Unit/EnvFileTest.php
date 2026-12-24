<?php

declare(strict_types=1);

use Marko\Config\Env;
use Marko\Config\EnvFile;
use Marko\Config\Exceptions\EnvFileException;
use Marko\Core\Exceptions\MarkoException;
use Marko\Core\Path\ProjectPaths;
use Marko\Env\EnvLoader;

/**
 * A fresh project directory holding the given .env content.
 */
function envFileProject(
    ?string $contents,
): string {
    $directory = sys_get_temp_dir() . '/marko-envfile-' . bin2hex(random_bytes(8));
    mkdir($directory);

    if ($contents !== null) {
        file_put_contents($directory . '/.env', $contents);
    }

    return $directory;
}

function envFileFor(
    string $directory,
): EnvFile {
    return new EnvFile(new ProjectPaths($directory));
}

function forgetEnvFileVariable(
    string $name,
): void {
    unset($_ENV[$name]);
    putenv($name);
}

it('sets an empty variable and leaves every other byte of the file alone', function (): void {
    $name = 'MARKO_ENVFILE_TEST_EMPTY';
    $original = "# comment\r\nA=1\r\n\r\nB=\"two\"\r\n$name=\r\n$name=later\r\n";
    $expected = "# comment\r\nA=1\r\n\r\nB=\"two\"\r\n$name=new-value\r\n$name=later\r\n";

    foreach ([false, true] as $afterEnvLoader) {
        $directory = envFileProject($original);
        forgetEnvFileVariable($name);

        if ($afterEnvLoader) {
            new EnvLoader()->load($directory);
        }

        envFileFor($directory)->set($name, 'new-value');
        forgetEnvFileVariable($name);

        expect(file_get_contents($directory . '/.env'))->toBe($expected);
    }
});

it('appends a missing variable on its own line', function (): void {
    $name = 'MARKO_ENVFILE_TEST_MISSING';

    foreach (["A=1\n# $name=old\n", "A=1\n# $name=old"] as $original) {
        $directory = envFileProject($original);

        envFileFor($directory)->set($name, 'new-value');

        expect(file_get_contents($directory . '/.env'))->toBe("A=1\n# $name=old\n$name=new-value\n");
    }
});

it('refuses a variable that already has a value and leaves the file unchanged', function (): void {
    $name = 'MARKO_ENVFILE_TEST_FILLED';

    foreach (["$name=abc\n", "$name=\"abc\"\n", "  $name  =  abc  \n"] as $original) {
        $directory = envFileProject($original);

        expect(fn () => envFileFor($directory)->set($name, 'new-value'))
            ->toThrow(EnvFileException::class, $name)
            ->and(file_get_contents($directory . '/.env'))->toBe($original);
    }
});

/**
 * The strings among trace arguments, nested arrays included. Objects are
 * skipped: a SensitiveParameterValue holds a value but does not expose it.
 *
 * @return list<string>
 */
function traceStrings(
    array $arguments,
): array {
    $strings = [];

    foreach ($arguments as $argument) {
        if (is_string($argument)) {
            $strings[] = $argument;
        } elseif (is_array($argument)) {
            array_push($strings, ...traceStrings($argument));
        }
    }

    return $strings;
}

/**
 * Every string an exception chain exposes: message, context, suggestion and
 * the arguments of each trace frame.
 */
function exposedText(
    Throwable $exception,
): string {
    $text = '';

    for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
        $text .= $current->getMessage() . "\n";

        if ($current instanceof MarkoException) {
            $text .= $current->getContext() . "\n" . $current->getSuggestion() . "\n";
        }

        foreach ($current->getTrace() as $frame) {
            $text .= implode("\n", traceStrings($frame['args'] ?? [])) . "\n";
        }
    }

    return $text;
}

it('never shows the existing or the new value in the exception', function (): void {
    $name = 'MARKO_ENVFILE_TEST_LEAK';
    $existing = 'existing-secret-0123456789abcdef';
    $new = 'brand-new-secret-9876543210fedcba';
    $directory = envFileProject("$name=$existing\n");
    $previous = ini_get('zend.exception_ignore_args');
    ini_set('zend.exception_ignore_args', '0');

    try {
        envFileFor($directory)->set($name, $new);
        $caught = null;
    } catch (EnvFileException $caught) {
    } finally {
        ini_set('zend.exception_ignore_args', $previous);
    }

    $text = $caught === null ? '' : exposedText($caught);

    expect($caught)->toBeInstanceOf(EnvFileException::class)
        ->and($text)->not->toContain($existing)
        ->not->toContain($new);
});

it('throws when there is no .env file and does not create one', function (): void {
    $directory = envFileProject(null);

    expect(fn () => envFileFor($directory)->set('MARKO_ENVFILE_TEST_NOFILE', 'new-value'))
        ->toThrow(EnvFileException::class, $directory . '/.env')
        ->and(file_exists($directory . '/.env'))->toBeFalse();
});

it('refuses when the real environment overrides the file', function (): void {
    $name = 'MARKO_ENVFILE_TEST_OVERRIDE';
    $cases = [
        'set and different' => ["$name=\n", 'real-value'],
        'set but missing from the file' => ["A=1\n", 'real-value'],
        'set to an empty string but missing from the file' => ["A=1\n", ''],
    ];

    foreach ($cases as [$original, $real]) {
        $directory = envFileProject($original);
        $_ENV[$name] = $real;

        try {
            expect(fn () => envFileFor($directory)->set($name, 'new-value'))
                ->toThrow(EnvFileException::class, 'environment')
                ->and(file_get_contents($directory . '/.env'))->toBe($original);
        } finally {
            forgetEnvFileVariable($name);
        }
    }
});

it('writes a value EnvLoader reads back', function (): void {
    $name = 'MARKO_ENVFILE_TEST_ROUNDTRIP';
    $key = 'base64:+/ab+cd/ef0123456789ABCDEFGHIJKLMNOPQRSTUVWX==';
    $originals = [
        'an empty line' => "$name=\n",
        'a byte order mark before the name' => "\xEF\xBB\xBF$name=\n",
        'an export line' => "export $name=\n",
    ];

    foreach ($originals as $label => $original) {
        $directory = envFileProject($original);
        forgetEnvFileVariable($name);

        envFileFor($directory)->set($name, $key);
        new EnvLoader()->load($directory);

        try {
            expect($_ENV[$name] ?? null)->toBe($key);

            if ($label !== 'an empty line') {
                expect(file_get_contents($directory . '/.env'))->toContain($original);
            }
        } finally {
            forgetEnvFileVariable($name);
        }
    }
});

it('writes through a symlinked .env and keeps the link', function (): void {
    $name = 'MARKO_ENVFILE_TEST_SYMLINK';
    $directory = envFileProject(null);
    mkdir($directory . '/shared');
    file_put_contents($directory . '/shared/env', "A=1\n$name=\n");
    symlink($directory . '/shared/env', $directory . '/.env');

    envFileFor($directory)->set($name, 'new-value');

    expect(is_link($directory . '/.env'))->toBeTrue()
        ->and(readlink($directory . '/.env'))->toBe($directory . '/shared/env')
        ->and(file_get_contents($directory . '/shared/env'))->toBe("A=1\n$name=new-value\n");

    $dangling = envFileProject(null);
    symlink($dangling . '/missing', $dangling . '/.env');

    expect(fn () => envFileFor($dangling)->set($name, 'new-value'))
        ->toThrow(EnvFileException::class, $dangling . '/.env')
        ->and(file_exists($dangling . '/missing'))->toBeFalse()
        ->and(is_link($dangling . '/.env'))->toBeTrue();
});

it('keeps the file mode', function (int $mode): void {
    $name = 'MARKO_ENVFILE_TEST_MODE';
    $directory = envFileProject("$name=\n");
    chmod($directory . '/.env', $mode);

    envFileFor($directory)->set($name, 'new-value');
    clearstatcache(true, $directory . '/.env');

    expect(fileperms($directory . '/.env') & 0777)->toBe($mode)
        ->and(file_get_contents($directory . '/.env'))->toBe("$name=new-value\n");
})->with([0600, 0640]);

it('refuses a .env that is not writable and leaves it unchanged', function (): void {
    $name = 'MARKO_ENVFILE_TEST_READONLY';
    $directory = envFileProject("$name=\n");
    chmod($directory . '/.env', 0400);

    try {
        expect(fn () => envFileFor($directory)->set($name, 'new-value'))
            ->toThrow(EnvFileException::class, $directory . '/.env')
            ->and(file_get_contents($directory . '/.env'))->toBe("$name=\n");
    } finally {
        chmod($directory . '/.env', 0600);
    }
})->skip(fn (): bool => posix_geteuid() === 0, 'Root ignores file permissions');

it('throws and leaves the file unchanged when the directory is not writable', function (): void {
    $name = 'MARKO_ENVFILE_TEST_READONLYDIR';
    $directory = envFileProject("$name=\n");
    chmod($directory, 0500);

    try {
        expect(fn () => envFileFor($directory)->set($name, 'new-value'))
            ->toThrow(EnvFileException::class, $directory)
            ->and(file_get_contents($directory . '/.env'))->toBe("$name=\n");
    } finally {
        chmod($directory, 0700);
    }
})->skip(fn (): bool => posix_geteuid() === 0, 'Root ignores file permissions');

/**
 * An EnvFile whose temporary file is created and partly written, then the
 * write fails, like a full disk.
 */
readonly class HalfWritingEnvFile extends EnvFile
{
    protected function writeTempFile(
        string $path,
        string $temporaryPath,
        #[SensitiveParameter] string $contents,
    ): void {
        file_put_contents($temporaryPath, substr($contents, 0, 10));

        throw EnvFileException::notWritable(path: $path, reason: 'No space left on device');
    }
}

/**
 * The names in a directory, without . and ..
 *
 * @return list<string>
 */
function directoryEntries(
    string $directory,
): array {
    return array_values(array_diff(scandir($directory), ['.', '..']));
}

it('leaves no temporary file behind', function (): void {
    $name = 'MARKO_ENVFILE_TEST_TEMPFILE';
    $other = 'other-secret-0123456789abcdefghij';
    $new = 'brand-new-secret-9876543210fedcba';
    $original = "OTHER=$other\n$name=\n";

    $directory = envFileProject($original);
    envFileFor($directory)->set($name, $new);

    expect(directoryEntries($directory))->toBe(['.env']);

    $failing = envFileProject($original);
    $previous = ini_get('zend.exception_ignore_args');
    ini_set('zend.exception_ignore_args', '0');

    try {
        new HalfWritingEnvFile(new ProjectPaths($failing))->set($name, $new);
        $caught = null;
    } catch (EnvFileException $caught) {
    } finally {
        ini_set('zend.exception_ignore_args', $previous);
    }

    $text = $caught === null ? '' : exposedText($caught);

    expect($caught)->toBeInstanceOf(EnvFileException::class)
        ->and($caught?->getPrevious())->toBeNull()
        ->and(directoryEntries($failing))->toBe(['.env'])
        ->and(file_get_contents($failing . '/.env'))->toBe($original)
        ->and($text)->toContain('No space left on device')
        ->not->toContain($other)
        ->not->toContain($new);
});

/**
 * Rotates after EnvLoader::load() of the directory, the state the CLI is in,
 * then reads the result back the way the application does.
 *
 * @return array{key: ?string, previous: list<string>}
 */
function rotateAndReadBack(
    string $directory,
    string $name,
    string $previousName,
    string $newKey,
): array {
    forgetEnvFileVariable($name);
    forgetEnvFileVariable($previousName);
    new EnvLoader()->load($directory);

    try {
        envFileFor($directory)->rotate(
            $name,
            $newKey,
            $previousName,
            fn (string $key): bool => str_starts_with($key, 'old'),
        );
    } finally {
        forgetEnvFileVariable($name);
        forgetEnvFileVariable($previousName);
    }

    new EnvLoader()->load($directory);

    try {
        return [
            'key' => $_ENV[$name] ?? null,
            'previous' => Env::list($previousName, []),
        ];
    } finally {
        forgetEnvFileVariable($name);
        forgetEnvFileVariable($previousName);
    }
}

it('replaces the key and puts the old one first in the previous keys', function (
    string $previousLine,
    array $expected,
    string $expectedLine,
): void {
    $name = 'MARKO_ENVFILE_TEST_ROTATE';
    $previousName = 'MARKO_ENVFILE_TEST_ROTATE_PREVIOUS';
    $directory = envFileProject("A=1\n$name=old-key\n$previousLine");

    $result = rotateAndReadBack($directory, $name, $previousName, 'new-key');

    expect($result['key'])->toBe('new-key')
        ->and($result['previous'])->toBe($expected)
        ->and(file_get_contents($directory . '/.env'))->toBe("A=1\n$name=new-key\n$expectedLine\n");
})->with([
    'previous keys missing' => ['', ['old-key'], 'MARKO_ENVFILE_TEST_ROTATE_PREVIOUS=old-key'],
    'previous keys empty' => [
        "MARKO_ENVFILE_TEST_ROTATE_PREVIOUS=\n",
        ['old-key'],
        'MARKO_ENVFILE_TEST_ROTATE_PREVIOUS=old-key',
    ],
    'two previous keys' => [
        "MARKO_ENVFILE_TEST_ROTATE_PREVIOUS=old-a,old-b\n",
        ['old-key', 'old-a', 'old-b'],
        'MARKO_ENVFILE_TEST_ROTATE_PREVIOUS=old-key,old-a,old-b',
    ],
    'two previous keys in quotes' => [
        "MARKO_ENVFILE_TEST_ROTATE_PREVIOUS=\"old-a, old-b\"\n",
        ['old-key', 'old-a', 'old-b'],
        'MARKO_ENVFILE_TEST_ROTATE_PREVIOUS=old-key,old-a, old-b',
    ],
]);

it('only sets the key when there is no old one', function (
    string $original,
    string $expected,
): void {
    $directory = envFileProject($original);

    envFileFor($directory)->rotate(
        'MARKO_ENVFILE_TEST_ONLYSET',
        'new-key',
        'MARKO_ENVFILE_TEST_ONLYSET_PREVIOUS',
        fn (string $key): bool => false,
    );

    expect(file_get_contents($directory . '/.env'))->toBe($expected);
})->with([
    'key empty' => [
        "MARKO_ENVFILE_TEST_ONLYSET=\nMARKO_ENVFILE_TEST_ONLYSET_PREVIOUS=old-a\n",
        "MARKO_ENVFILE_TEST_ONLYSET=new-key\nMARKO_ENVFILE_TEST_ONLYSET_PREVIOUS=old-a\n",
    ],
    'key missing' => [
        "A=1\n",
        "A=1\nMARKO_ENVFILE_TEST_ONLYSET=new-key\n",
    ],
]);

it('does not list a key twice', function (string $previous): void {
    $directory = envFileProject("MARKO_ENVFILE_TEST_TWICE=old-key\nMARKO_ENVFILE_TEST_TWICE_PREVIOUS=$previous\n");

    envFileFor($directory)->rotate(
        'MARKO_ENVFILE_TEST_TWICE',
        'new-key',
        'MARKO_ENVFILE_TEST_TWICE_PREVIOUS',
        fn (string $key): bool => true,
    );

    expect(file_get_contents($directory . '/.env'))
        ->toBe("MARKO_ENVFILE_TEST_TWICE=new-key\nMARKO_ENVFILE_TEST_TWICE_PREVIOUS=$previous\n");
})->with([
    'plain' => 'old-a,old-key',
    'with spaces and an empty item' => 'old-a, old-key ,,',
    'in quotes' => '"old-key, old-a"',
]);

it('refuses an old value that is not a usable key and changes nothing', function (): void {
    $name = 'MARKO_ENVFILE_TEST_UNUSABLE';
    $original = "$name=not-a-key\nMARKO_ENVFILE_TEST_UNUSABLE_PREVIOUS=old-a\n";
    $directory = envFileProject($original);
    $caught = null;

    try {
        envFileFor($directory)->rotate(
            $name,
            'new-key',
            'MARKO_ENVFILE_TEST_UNUSABLE_PREVIOUS',
            fn (string $key): bool => false,
        );
    } catch (EnvFileException $caught) {
    }

    expect($caught)->toBeInstanceOf(EnvFileException::class)
        ->and($caught?->getMessage())->toContain($name)
        ->and($caught?->getSuggestion())->toContain('--write')
        ->and(file_get_contents($directory . '/.env'))->toBe($original)
        ->and(directoryEntries($directory))->toBe(['.env']);
});

it('refuses an old value that cannot be stored in a list and changes nothing', function (string $line): void {
    $original = "$line\nMARKO_ENVFILE_TEST_UNLISTABLE_PREVIOUS=old-a\n";
    $directory = envFileProject($original);
    $caught = null;

    try {
        envFileFor($directory)->rotate(
            'MARKO_ENVFILE_TEST_UNLISTABLE',
            'new-key',
            'MARKO_ENVFILE_TEST_UNLISTABLE_PREVIOUS',
            fn (string $key): bool => true,
        );
    } catch (EnvFileException $caught) {
    }

    expect($caught)->toBeInstanceOf(EnvFileException::class)
        ->and($caught?->getMessage())->toContain('MARKO_ENVFILE_TEST_UNLISTABLE')
        ->and($caught?->getSuggestion())->toContain('variable of its own')
        ->and(file_get_contents($directory . '/.env'))->toBe($original)
        ->and(directoryEntries($directory))->toBe(['.env']);
})->with([
    'a comma' => 'MARKO_ENVFILE_TEST_UNLISTABLE=old,key',
    'quoted with outer spaces' => 'MARKO_ENVFILE_TEST_UNLISTABLE=" old-key "',
]);

it('refuses when the real environment overrides the previous keys', function (): void {
    $name = 'MARKO_ENVFILE_TEST_ROTATEOVERRIDE';
    $previousName = 'MARKO_ENVFILE_TEST_ROTATEOVERRIDE_PREVIOUS';
    $cases = [
        'previous keys set and different' => ["$name=old-key\n$previousName=old-a\n", $previousName, 'real-value'],
        'previous keys set but missing from the file' => ["$name=old-key\n", $previousName, 'real-value'],
        'key set and different' => ["$name=old-key\n$previousName=old-a\n", $name, 'real-value'],
    ];

    foreach ($cases as [$original, $overridden, $real]) {
        $directory = envFileProject($original);
        $_ENV[$overridden] = $real;

        try {
            expect(fn () => envFileFor($directory)->rotate(
                $name,
                'new-key',
                $previousName,
                fn (string $key): bool => true,
            ))
                ->toThrow(EnvFileException::class, 'environment')
                ->and(file_get_contents($directory . '/.env'))->toBe($original);
        } finally {
            forgetEnvFileVariable($overridden);
        }
    }
});

it('refuses to set a value that would be read back differently', function (string $value): void {
    $name = 'MARKO_ENVFILE_TEST_SETREADBACK';
    $directory = envFileProject("A=1\n$name=\n");

    expect(fn () => envFileFor($directory)->set($name, $value))
        ->toThrow(EnvFileException::class, $name)
        ->and(file_get_contents($directory . '/.env'))->toBe("A=1\n$name=\n");
})->with([
    'a line break' => "a\nOTHER=b",
    'matching quotes' => '"abc"',
    'outer spaces' => ' abc ',
]);

it('refuses a result that would be read back differently', function (
    string $original,
    string $newKey,
): void {
    $directory = envFileProject($original);

    expect(fn () => envFileFor($directory)->rotate(
        'MARKO_ENVFILE_TEST_READBACK',
        $newKey,
        'MARKO_ENVFILE_TEST_READBACK_PREVIOUS',
        fn (string $key): bool => true,
    ))
        ->toThrow(EnvFileException::class, 'MARKO_ENVFILE_TEST_READBACK')
        ->and(file_get_contents($directory . '/.env'))->toBe($original);
})->with([
    'a list that starts and ends with a quote' => [
        "MARKO_ENVFILE_TEST_READBACK=\"old-key\nMARKO_ENVFILE_TEST_READBACK_PREVIOUS=old-a\"\n",
        'new-key',
    ],
    'a key that starts and ends with a quote' => [
        "MARKO_ENVFILE_TEST_READBACK=old-key\n",
        '"new-key"',
    ],
]);

/**
 * The keys of one leak case. Kept out of the test's arguments: the exception
 * trace holds the test closure's frame, and a dataset value would show there.
 *
 * @return array{old: string, previous: string, new: string, accepted: bool}
 */
function rotateLeakCase(
    string $label,
): array {
    $case = [
        'old' => 'old-secret-0123456789abcdef',
        'previous' => 'listed-secret-fedcba9876543210',
        'new' => 'new-secret-abcdef0123456789',
        'accepted' => true,
    ];

    return match ($label) {
        'an old key that is not accepted' => [...$case, 'accepted' => false],
        'an old key that cannot be stored' => [...$case, 'old' => 'old-secret,0123456789abcdef'],
        default => [...$case, 'new' => '"new-secret-abcdef0123456789"'],
    };
}

it('never shows a key in the exception', function (string $label): void {
    $case = rotateLeakCase($label);
    $name = 'MARKO_ENVFILE_TEST_ROTATELEAK';
    $previousName = 'MARKO_ENVFILE_TEST_ROTATELEAK_PREVIOUS';
    $directory = envFileProject("$name={$case['old']}\n$previousName={$case['previous']}\n");
    $ignoreArgs = ini_get('zend.exception_ignore_args');
    ini_set('zend.exception_ignore_args', '0');

    try {
        envFileFor($directory)->rotate(
            $name,
            $case['new'],
            $previousName,
            fn (string $key): bool => $case['accepted'],
        );
        $caught = null;
    } catch (EnvFileException $caught) {
    } finally {
        ini_set('zend.exception_ignore_args', $ignoreArgs);
    }

    $text = $caught === null ? '' : exposedText($caught);

    expect($caught)->toBeInstanceOf(EnvFileException::class)
        ->and($text)->not->toContain($case['old'])
        ->not->toContain($case['previous'])
        ->not->toContain($case['new']);
})->with([
    'an old key that is not accepted',
    'an old key that cannot be stored',
    'a new key that is read back differently',
]);

it('refuses while another process is changing the file and leaves it unchanged', function (): void {
    $name = 'MARKO_ENVFILE_TEST_LOCKED';
    $directory = envFileProject("$name=\n");
    $other = fopen($directory . '/.env', 'r+');
    flock($other, LOCK_EX);

    try {
        expect(fn () => envFileFor($directory)->set($name, 'new-value'))
            ->toThrow(EnvFileException::class, 'another process')
            ->and(file_get_contents($directory . '/.env'))->toBe("$name=\n")
            ->and(directoryEntries($directory))->toBe(['.env']);
    } finally {
        flock($other, LOCK_UN);
        fclose($other);
    }
});

/**
 * What EnvLoader reads for a name in the directory's .env, or null when it defines none.
 */
function loadedValue(
    string $directory,
    string $name,
): ?string {
    forgetEnvFileVariable($name);
    new EnvLoader()->load($directory);

    try {
        return $_ENV[$name] ?? null;
    } finally {
        forgetEnvFileVariable($name);
    }
}

it('reads every line like EnvLoader does', function (string $rawValue): void {
    $name = 'MARKO_ENVFILE_TEST_SAMELINE';
    $previousName = 'MARKO_ENVFILE_TEST_SAMELINE_PREVIOUS';
    $original = "A=1\n$name=$rawValue\n";
    $loaded = loadedValue(envFileProject($original), $name);
    $setDirectory = envFileProject($original);

    if ($loaded === '') {
        envFileFor($setDirectory)->set($name, 'new-value');

        expect(loadedValue($setDirectory, $name))->toBe('new-value');
    } else {
        expect(fn () => envFileFor($setDirectory)->set($name, 'new-value'))
            ->toThrow(EnvFileException::class, $name)
            ->and(file_get_contents($setDirectory . '/.env'))->toBe($original);
    }

    if ($loaded === '') {
        return;
    }

    $rotateDirectory = envFileProject($original);
    $rotate = fn () => envFileFor($rotateDirectory)->rotate(
        $name,
        'new-value',
        $previousName,
        fn (string $key): bool => true,
    );

    if (str_contains($loaded, ' #')) {
        expect($rotate)->toThrow(EnvFileException::class, $previousName)
            ->and(file_get_contents($rotateDirectory . '/.env'))->toBe($original);

        return;
    }

    $rotate();

    expect(file_get_contents($rotateDirectory . '/.env'))->toContain("\n$previousName=$loaded\n");
})->with([
    'plain' => 'abc',
    'padded' => '  abc  ',
    'double quotes' => '"abc"',
    'single quotes with a space' => "'a b'",
    'empty' => '',
    'spaces only' => '   ',
    'a color' => '#ff0000',
    'a # in a path' => '/a#b',
    'several #' => 'a#b#c',
    'a # and a word' => '# x',
    'a # in double quotes' => '"a#b"',
    'a # after whitespace in quotes' => '"a # b"',
    'a comment' => 'abc # note',
    'a comment after a tab' => "abc\t# note",
    'a comment after several spaces' => 'abc   # note',
    'a second #' => 'abc # one # two',
    'quotes in the comment' => 'abc # say "hi" and \'bye\'',
    'only a comment' => '  # note',
    'only a comment without a space' => ' #note',
    'a quoted value and a comment' => '"a b" # note',
    'a single-quoted value and a comment' => "'a b' # note",
    'a # in quotes and a comment' => '"a # b" # note',
    'quotes in the comment of a quoted value' => '"a b" # say "hi"',
    'empty quotes and a comment' => '"" # note',
]);

it('keeps the comment after a value it writes', function (string $eol): void {
    $setName = 'MARKO_ENVFILE_TEST_KEEPSET';
    $name = 'MARKO_ENVFILE_TEST_KEEPROTATE';
    $previousName = 'MARKO_ENVFILE_TEST_KEEPROTATE_PREVIOUS';

    $directory = envFileProject("A=1$eol$setName=  # a note$eol$setName=later$eol");
    envFileFor($directory)->set($setName, 'new-value');

    expect(file_get_contents($directory . '/.env'))
        ->toBe("A=1$eol$setName=new-value  # a note$eol$setName=later$eol");

    $directory = envFileProject("A=1$eol$name=\"old-key\" # now\t# a note$eol$previousName=old-a #   was$eol");
    envFileFor($directory)->rotate(
        $name,
        'new-key',
        $previousName,
        fn (string $key): bool => true,
    );

    expect(file_get_contents($directory . '/.env'))
        ->toBe("A=1$eol$name=new-key # now\t# a note$eol$previousName=old-key,old-a #   was$eol");
})->with([
    'a line feed' => "\n",
    'a carriage return and a line feed' => "\r\n",
]);

it('refuses a value that a comment would cut', function (): void {
    $name = 'MARKO_ENVFILE_TEST_CUT';
    $previousName = 'MARKO_ENVFILE_TEST_CUT_PREVIOUS';
    $original = "A=1\n$name=\n";
    $directory = envFileProject($original);

    try {
        envFileFor($directory)->set($name, 'abc # def');
        $caught = null;
    } catch (EnvFileException $caught) {
    }

    expect($caught)->toBeInstanceOf(EnvFileException::class)
        ->and($caught->getSuggestion())->toContain('whitespace followed by #')
        ->and(file_get_contents($directory . '/.env'))->toBe($original);

    try {
        envFileFor($directory)->rotate($name, 'abc # def', $previousName, fn (string $key): bool => true);
        $caught = null;
    } catch (EnvFileException $caught) {
    }

    expect($caught)->toBeInstanceOf(EnvFileException::class)
        ->and($caught->getSuggestion())->toContain('whitespace followed by #')
        ->and(file_get_contents($directory . '/.env'))->toBe($original);
});
