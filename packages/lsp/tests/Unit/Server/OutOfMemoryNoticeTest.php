<?php

declare(strict_types=1);

use Marko\Lsp\Server\OutOfMemoryNotice;

it('names the limit and how to raise it when the server ran out of memory', function (string $message): void {
    $notice = (new OutOfMemoryNotice())->fromError([
        'type' => E_ERROR,
        'message' => $message,
        'file' => '/app/Parser.php',
        'line' => 12,
    ]);

    expect($notice)->toBeString()
        ->and(str_contains($notice, 'ran out of memory'))->toBeTrue($notice)
        ->and(str_contains($notice, '134217728 bytes'))->toBeTrue($notice)
        ->and(str_contains($notice, 'MARKO_LSP_MEMORY_LIMIT'))->toBeTrue($notice)
        ->and(str_contains($notice, 'php -d memory_limit=512M vendor/bin/marko lsp:serve'))->toBeTrue($notice);
})->with([
    'allowed size' => 'Allowed memory size of 134217728 bytes exhausted (tried to allocate 4096 bytes)',
    'hard limit' => 'Hard memory limit of 134217728 bytes exhausted (tried to allocate 4096 bytes)',
]);

it('stays silent for no error and for other errors', function (?array $error): void {
    expect((new OutOfMemoryNotice())->fromError($error))->toBeNull();
})->with([
    'no error' => [null],
    'other fatal error' => [['type' => E_ERROR, 'message' => 'Uncaught Exception: boom', 'file' => 'a.php', 'line' => 1]],
    'memory text in a warning' => [[
        'type' => E_WARNING,
        'message' => 'Allowed memory size of 134217728 bytes exhausted (tried to allocate 1 bytes)',
        'file' => 'a.php',
        'line' => 1,
    ]],
]);

it('writes the notice to stderr when a process exhausts its memory', function (): void {
    $directory = sys_get_temp_dir() . '/marko-lsp-oom-' . bin2hex(random_bytes(8));
    mkdir($directory, 0777, true);
    $script = $directory . '/exhaust.php';
    file_put_contents($script, sprintf(
        "<?php\nrequire %s;\n(new Marko\\Lsp\\Server\\OutOfMemoryNotice())->register();\n\$hoard = [];\nwhile (true) {\n    \$hoard[] = str_repeat('x', 1048576);\n}\n",
        var_export(dirname(__DIR__, 5) . '/vendor/autoload.php', true),
    ));
    $environment = array_filter(
        getenv(),
        fn (string $name): bool => $name !== 'PARATEST'
            && $name !== 'TEST_TOKEN'
            && $name !== 'UNIQUE_TEST_TOKEN'
            && !str_starts_with($name, 'PEST_PARALLEL'),
        ARRAY_FILTER_USE_KEY,
    );

    $process = proc_open(
        [PHP_BINARY, '-d', 'memory_limit=16M', '-d', 'display_errors=0', '-d', 'log_errors=0', $script],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $directory,
        $environment,
    );
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    unlink($script);
    rmdir($directory);

    expect($stdout)->toBe('')
        ->and(str_contains($stderr, 'ran out of memory'))->toBeTrue($stderr)
        ->and(str_contains($stderr, '16777216 bytes'))->toBeTrue($stderr)
        ->and(str_contains($stderr, 'MARKO_LSP_MEMORY_LIMIT'))->toBeTrue($stderr);
});
