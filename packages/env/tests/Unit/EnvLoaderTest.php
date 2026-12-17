<?php

declare(strict_types=1);

use Marko\Env\EnvLoader;
use Marko\Env\Exceptions\EnvException;

beforeEach(function () {
    // Store original env state
    $this->originalEnv = $_ENV;

    // Create temp directory for test fixtures
    $this->tempDir = sys_get_temp_dir() . '/marko-env-test-' . bin2hex(random_bytes(8));
    mkdir($this->tempDir, 0777, true);
});

afterEach(function () {
    // Restore original env state
    $_ENV = $this->originalEnv;

    // Clean up any env vars we set via putenv
    $vars = [
        'TEST_VAR',
        'QUOTED_VAR',
        'SINGLE_QUOTED',
        'SPACED_VAR',
        'EMPTY_VAR',
        'EXISTING_VAR',
        'APP_ENV',
        'DB_HOST',
        'DB_PORT',
        'REAL_ENV_VAR',
        'HTTP_MARKO_ENV_LOADER_TEST',
        'MARKO_ENV_LOADER_TEST_SAFE',
    ];

    foreach ($vars as $var) {
        putenv($var);
    }

    // Clean up temp directory
    if (is_dir($this->tempDir)) {
        $files = glob($this->tempDir . '/{,.}*', GLOB_BRACE);
        foreach ($files ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($this->tempDir);
    }
});

it('loads simple key-value pairs from .env file', function () {
    file_put_contents($this->tempDir . '/.env', "TEST_VAR=hello\nAPP_ENV=testing");

    $loader = new EnvLoader();
    $loader->load($this->tempDir);

    expect($_ENV['TEST_VAR'])->toBe('hello')
        ->and($_ENV['APP_ENV'])->toBe('testing')
        ->and(getenv('TEST_VAR'))->toBe('hello')
        ->and(getenv('APP_ENV'))->toBe('testing');
});

it('handles double-quoted values', function () {
    file_put_contents($this->tempDir . '/.env', 'QUOTED_VAR="hello world"');

    $loader = new EnvLoader();
    $loader->load($this->tempDir);

    expect($_ENV['QUOTED_VAR'])->toBe('hello world');
});

it('handles single-quoted values', function () {
    file_put_contents($this->tempDir . '/.env', "SINGLE_QUOTED='hello world'");

    $loader = new EnvLoader();
    $loader->load($this->tempDir);

    expect($_ENV['SINGLE_QUOTED'])->toBe('hello world');
});

it('trims whitespace from names and values', function () {
    file_put_contents($this->tempDir . '/.env', '  SPACED_VAR  =  value  ');

    $loader = new EnvLoader();
    $loader->load($this->tempDir);

    expect($_ENV['SPACED_VAR'])->toBe('value');
});

it('skips comment lines', function () {
    file_put_contents($this->tempDir . '/.env', "# This is a comment\nTEST_VAR=value\n  # Another comment");

    $loader = new EnvLoader();
    $loader->load($this->tempDir);

    expect($_ENV['TEST_VAR'])->toBe('value')
        ->and(isset($_ENV['#']))->toBeFalse();
});

it('skips lines without equals sign', function () {
    file_put_contents($this->tempDir . '/.env', "invalid line\nTEST_VAR=value");

    $loader = new EnvLoader();
    $loader->load($this->tempDir);

    expect($_ENV['TEST_VAR'])->toBe('value');
});

it('handles empty values', function () {
    file_put_contents($this->tempDir . '/.env', 'EMPTY_VAR=');

    $loader = new EnvLoader();
    $loader->load($this->tempDir);

    expect($_ENV['EMPTY_VAR'])->toBe('');
});

it('handles values with equals signs', function () {
    file_put_contents($this->tempDir . '/.env', 'DB_URL=mysql://user:pass@host/db?charset=utf8');

    $loader = new EnvLoader();
    $loader->load($this->tempDir);

    expect($_ENV['DB_URL'])->toBe('mysql://user:pass@host/db?charset=utf8');
});

it('does not overwrite existing $_ENV variables', function () {
    $_ENV['EXISTING_VAR'] = 'original';

    file_put_contents($this->tempDir . '/.env', 'EXISTING_VAR=overwritten');

    $loader = new EnvLoader();
    $loader->load($this->tempDir);

    expect($_ENV['EXISTING_VAR'])->toBe('original');
});

it('does not overwrite existing getenv variables', function () {
    putenv('EXISTING_VAR=original');

    file_put_contents($this->tempDir . '/.env', 'EXISTING_VAR=overwritten');

    $loader = new EnvLoader();
    $loader->load($this->tempDir);

    expect(getenv('EXISTING_VAR'))->toBe('original');
});

it('mirrors real environment variables into $_ENV when no .env file exists', function () {
    // Simulate variables_order without E: $_ENV is empty, the value only exists in the real environment
    $_ENV = [];
    putenv('REAL_ENV_VAR=from-environment');

    $loader = new EnvLoader();
    $loader->load($this->tempDir); // No .env file exists

    expect($_ENV)->toHaveKey('REAL_ENV_VAR')
        ->and($_ENV['REAL_ENV_VAR'])->toBe('from-environment');
});

it('does not overwrite values already present in $_ENV when mirroring', function () {
    $_ENV['REAL_ENV_VAR'] = 'explicit';
    putenv('REAL_ENV_VAR=from-environment');

    $loader = new EnvLoader();
    $loader->load($this->tempDir);

    expect($_ENV['REAL_ENV_VAR'])->toBe('explicit');
});

it('keeps a real environment variable over the same key in .env', function () {
    $_ENV = [];
    putenv('REAL_ENV_VAR=from-environment');
    file_put_contents($this->tempDir . '/.env', 'REAL_ENV_VAR=from-dotenv');

    $loader = new EnvLoader();
    $loader->load($this->tempDir);

    expect($_ENV['REAL_ENV_VAR'])->toBe('from-environment')
        ->and(getenv('REAL_ENV_VAR'))->toBe('from-environment');
});

it('handles multiple variables', function () {
    $content = <<<'ENV'
APP_ENV=production
DB_HOST=localhost
DB_PORT=3306
ENV;

    file_put_contents($this->tempDir . '/.env', $content);

    $loader = new EnvLoader();
    $loader->load($this->tempDir);

    expect($_ENV['APP_ENV'])->toBe('production')
        ->and($_ENV['DB_HOST'])->toBe('localhost')
        ->and($_ENV['DB_PORT'])->toBe('3306');
});

it('skips empty lines', function () {
    $content = <<<'ENV'
TEST_VAR=value1

APP_ENV=testing

ENV;

    file_put_contents($this->tempDir . '/.env', $content);

    $loader = new EnvLoader();
    $loader->load($this->tempDir);

    expect($_ENV['TEST_VAR'])->toBe('value1')
        ->and($_ENV['APP_ENV'])->toBe('testing');
});

it('does not mirror HTTP_ prefixed variables from the real environment into $_ENV', function () {
    putenv('HTTP_MARKO_ENV_LOADER_TEST=1');
    unset($_ENV['HTTP_MARKO_ENV_LOADER_TEST']);

    $loader = new EnvLoader();
    $loader->load($this->tempDir);

    expect($_ENV)->not->toHaveKey('HTTP_MARKO_ENV_LOADER_TEST');
});

it('throws when a .env line defines an HTTP_ variable', function () {
    file_put_contents($this->tempDir . '/.env', "HTTP_MARKO_ENV_LOADER_TEST=1\nMARKO_ENV_LOADER_TEST_SAFE=ok");

    $loader = new EnvLoader();

    expect(fn () => $loader->load($this->tempDir))->toThrow(EnvException::class);
});

it('names the variable and suggests a rename in the HTTP_ variable error', function () {
    file_put_contents($this->tempDir . '/.env', "TEST_VAR=hello\nHTTP_MARKO_ENV_LOADER_TEST=1");

    $loader = new EnvLoader();

    try {
        $loader->load($this->tempDir);
        $exception = null;
    } catch (EnvException $exception) {
    }

    expect($exception)->toBeInstanceOf(EnvException::class)
        ->and($exception->getMessage())->toContain('HTTP_MARKO_ENV_LOADER_TEST')
        ->and($exception->getContext())->toContain('line 2')
        ->and($exception->getSuggestion())
        ->toContain('Rename')
        ->toContain('HTTP_');
});

it('still loads other variables from a .env file without HTTP_ names', function () {
    file_put_contents($this->tempDir . '/.env', "MARKO_ENV_LOADER_TEST_SAFE=ok\nTEST_VAR=hello");

    $loader = new EnvLoader();
    $loader->load($this->tempDir);

    expect($_ENV['MARKO_ENV_LOADER_TEST_SAFE'])->toBe('ok')
        ->and($_ENV['TEST_VAR'])->toBe('hello');
});

it('ignores a comment after an unquoted value', function (string $line, string $expected) {
    file_put_contents($this->tempDir . '/.env', $line);

    $loader = new EnvLoader();
    $loader->load($this->tempDir);

    expect($_ENV['TEST_VAR'])->toBe($expected);
})->with([
    'one space' => ['TEST_VAR=abc # note', 'abc'],
    'a tab' => ["TEST_VAR=abc\t# note", 'abc'],
    'several spaces' => ['TEST_VAR=abc   # note', 'abc'],
    'a second #' => ['TEST_VAR=abc # one # two', 'abc'],
    'quotes in the comment' => ['TEST_VAR=abc # say "hi" and \'bye\'', 'abc'],
]);

it('reads a value that is only a comment as empty', function (string $line) {
    file_put_contents($this->tempDir . '/.env', $line);

    $loader = new EnvLoader();
    $loader->load($this->tempDir);

    expect($_ENV['TEST_VAR'])->toBe('');
})->with([
    'spaces then a comment' => ['TEST_VAR=  # note'],
    'one space then a comment' => ['TEST_VAR= #note'],
]);

it('keeps a # that does not follow whitespace', function (string $line, string $expected) {
    file_put_contents($this->tempDir . '/.env', $line);

    $loader = new EnvLoader();
    $loader->load($this->tempDir);

    expect($_ENV['TEST_VAR'])->toBe($expected);
})->with([
    'a color' => ['TEST_VAR=#ff0000', '#ff0000'],
    'a path' => ['TEST_VAR=/a#b', '/a#b'],
    'several #' => ['TEST_VAR=a#b#c', 'a#b#c'],
    'a # and a word' => ['TEST_VAR=# x', '# x'],
]);

it('keeps a # inside quotes', function (string $line, string $expected) {
    file_put_contents($this->tempDir . '/.env', $line);

    $loader = new EnvLoader();
    $loader->load($this->tempDir);

    expect($_ENV['TEST_VAR'])->toBe($expected);
})->with([
    'double quotes' => ['TEST_VAR="a#b"', 'a#b'],
    'single quotes' => ["TEST_VAR='a#b'", 'a#b'],
    'double quotes with whitespace' => ['TEST_VAR="a # b"', 'a # b'],
    'single quotes with whitespace' => ["TEST_VAR='a # b'", 'a # b'],
]);

it('ignores a comment after a quoted value', function (string $line, string $expected) {
    file_put_contents($this->tempDir . '/.env', $line);

    $loader = new EnvLoader();
    $loader->load($this->tempDir);

    expect($_ENV['TEST_VAR'])->toBe($expected);
})->with([
    'double quotes' => ['TEST_VAR="a b" # note', 'a b'],
    'single quotes' => ["TEST_VAR='a b' # note", 'a b'],
    'a # inside the quotes' => ['TEST_VAR="a # b" # note', 'a # b'],
    'quotes in the comment' => ['TEST_VAR="a b" # say "hi"', 'a b'],
    'empty quotes' => ['TEST_VAR="" # note', ''],
]);
