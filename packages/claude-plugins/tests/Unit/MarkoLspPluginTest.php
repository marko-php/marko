<?php

declare(strict_types=1);

describe('marko-lsp plugin', function (): void {
    beforeEach(function (): void {
        $this->pluginRoot = dirname(__DIR__, 2) . '/plugins/marko-lsp';
        $this->pluginJsonPath = $this->pluginRoot . '/.claude-plugin/plugin.json';
        $this->lspJsonPath = $this->pluginRoot . '/.lsp.json';
        $this->shimPath = $this->pluginRoot . '/bin/marko-lsp';
    });

    it(
        'plugin.json declares name "marko-lsp" and a description matching the marketplace.json entry',
        function (): void {
            $manifest = json_decode(file_get_contents($this->pluginJsonPath), true);

            expect(file_exists($this->pluginJsonPath))->toBeTrue()
                ->and($manifest['name'])->toBe('marko-lsp')
                ->and($manifest['description'])->toBe(
                    'Marko language server for Claude Code: config keys, templates, translations and attributes.',
                );
        },
    );

    it('plugin.json includes author with name "Marko Framework"', function (): void {
        $manifest = json_decode(file_get_contents($this->pluginJsonPath), true);

        expect($manifest['author'])->toBeArray()
            ->and($manifest['author']['name'])->toBe('Marko Framework');
    });

    it('plugin.json does not include a version field', function (): void {
        $manifest = json_decode(file_get_contents($this->pluginJsonPath), true);

        expect(array_key_exists('version', $manifest))->toBeFalse();
    });

    it(
        '.lsp.json top-level structure is an object keyed by server name (not wrapped in lspServers per Task 001 F1 verbatim)',
        function (): void {
            $lsp = json_decode(file_get_contents($this->lspJsonPath), true);

            expect(file_exists($this->lspJsonPath))->toBeTrue()
                ->and(array_key_exists('marko-lsp', $lsp))->toBeTrue()
                ->and(array_key_exists('lspServers', $lsp))->toBeFalse();
        },
    );

    it('.lsp.json marko-lsp.command is "${CLAUDE_PLUGIN_ROOT}/bin/marko-lsp"', function (): void {
        $lsp = json_decode(file_get_contents($this->lspJsonPath), true);

        expect($lsp['marko-lsp']['command'])->toBe('${CLAUDE_PLUGIN_ROOT}/bin/marko-lsp');
    });

    it('.lsp.json marko-lsp.args is an empty array (subcommand hardcoded inside the shim)', function (): void {
        $lsp = json_decode(file_get_contents($this->lspJsonPath), true);

        expect($lsp['marko-lsp']['args'])->toBeArray()
            ->and($lsp['marko-lsp']['args'])->toHaveCount(0);
    });

    it(
        '.lsp.json marko-lsp.extensionToLanguage maps only .php to php (no .latte for v1, per Task 001 F9)',
        function (): void {
            $lsp = json_decode(file_get_contents($this->lspJsonPath), true);
            $ext = $lsp['marko-lsp']['extensionToLanguage'];

            expect($ext)->toBeArray()
                ->and($ext)->toHaveCount(1)
                ->and(array_key_exists('.php', $ext))->toBeTrue()
                ->and($ext['.php'])->toBe('php')
                ->and(array_key_exists('.latte', $ext))->toBeFalse();
        },
    );

    it('.lsp.json each extensionToLanguage key starts with a leading dot', function (): void {
        $lsp = json_decode(file_get_contents($this->lspJsonPath), true);
        $ext = $lsp['marko-lsp']['extensionToLanguage'];

        foreach (array_keys($ext) as $key) {
            expect(str_starts_with($key, '.'))->toBeTrue();
        }
    });

    it('bin/marko-lsp shim script exists, has POSIX shebang, is committed with executable bit set', function (): void {
        $contents = file_exists($this->shimPath) ? file_get_contents($this->shimPath) : '';

        expect(file_exists($this->shimPath))->toBeTrue()
            ->and(str_starts_with($contents, '#!/bin/sh'))->toBeTrue()
            ->and(is_executable($this->shimPath))->toBeTrue();
    });

    it('bin/marko-lsp searches for marko binary in order: ./vendor/bin/marko then marko on PATH', function (): void {
        $contents = file_get_contents($this->shimPath);

        expect(str_contains($contents, './vendor/bin/marko'))->toBeTrue()
            ->and(str_contains($contents, 'command -v marko'))->toBeTrue();
    });

    it('bin/marko-lsp execs the discovered binary with "lsp:serve" plus any forwarded args', function (): void {
        $contents = file_get_contents($this->shimPath);

        expect(str_contains($contents, 'lsp:serve'))->toBeTrue()
            ->and(str_contains($contents, '"$@"'))->toBeTrue();
    });

    it('bin/marko-lsp prints a loud error to stderr and exits 1 when no marko binary is found', function (): void {
        $contents = file_get_contents($this->shimPath);

        expect(str_contains($contents, '>&2'))->toBeTrue()
            ->and(str_contains($contents, 'exit 1'))->toBeTrue();
    });
});

/**
 * @param array<string, string> $environment
 * @return array{stdout: string, stderr: string, exit: int}
 */
function runMarkoLspShim(
    string $workingDirectory,
    array $environment,
): array {
    $shim = dirname(__DIR__, 2) . '/plugins/marko-lsp/bin/marko-lsp';
    $process = proc_open(
        ['/bin/sh', $shim, '--stdio'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $workingDirectory,
        $environment,
    );
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return ['stdout' => $stdout, 'stderr' => $stderr, 'exit' => proc_close($process)];
}

function writeMarkoLspStub(
    string $path,
): void {
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }

    file_put_contents(
        $path,
        "#!/usr/bin/env php\n<?php\necho implode(' ', array_slice(\$argv, 1)), '|', ini_get('memory_limit');\n",
    );
    chmod($path, 0755);
}

describe('marko-lsp launcher memory limit', function (): void {
    beforeEach(function (): void {
        $this->projectDirectory = sys_get_temp_dir() . '/marko-lsp-' . bin2hex(random_bytes(8));
        mkdir($this->projectDirectory, 0777, true);
        $this->environment = [
            'PATH' => dirname(PHP_BINARY) . ':/usr/bin:/bin',
            'HOME' => $this->projectDirectory,
        ];
    });

    afterEach(function (): void {
        foreach (['/vendor/bin/marko', '/pathbin/marko'] as $stub) {
            if (is_file($this->projectDirectory . $stub)) {
                unlink($this->projectDirectory . $stub);
            }
        }

        foreach (['/vendor/bin', '/vendor', '/pathbin', ''] as $directory) {
            if (is_dir($this->projectDirectory . $directory)) {
                rmdir($this->projectDirectory . $directory);
            }
        }
    });

    it('starts PHP with the memory limit from MARKO_LSP_MEMORY_LIMIT', function (): void {
        writeMarkoLspStub($this->projectDirectory . '/vendor/bin/marko');

        $result = runMarkoLspShim(
            $this->projectDirectory,
            $this->environment + ['MARKO_LSP_MEMORY_LIMIT' => '512M'],
        );

        expect($result['stdout'])->toBe('lsp:serve --stdio|512M', $result['stderr']);
    });

    it(
        'leaves the command line unchanged when MARKO_LSP_MEMORY_LIMIT is unset or empty',
        function (?string $value): void {
            writeMarkoLspStub($this->projectDirectory . '/vendor/bin/marko');
            $default = trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r \'echo ini_get("memory_limit");\''));
            $environment = $value === null
                ? $this->environment
                : $this->environment + ['MARKO_LSP_MEMORY_LIMIT' => $value];

            $result = runMarkoLspShim($this->projectDirectory, $environment);

            expect($result['stdout'])->toBe('lsp:serve --stdio|' . $default, $result['stderr']);
        },
    )->with([
        'unset' => [null],
        'empty' => [''],
    ]);

    it('refuses a memory limit PHP would misread', function (string $value): void {
        writeMarkoLspStub($this->projectDirectory . '/vendor/bin/marko');

        $result = runMarkoLspShim(
            $this->projectDirectory,
            $this->environment + ['MARKO_LSP_MEMORY_LIMIT' => $value],
        );

        expect($result['exit'])->toBe(1)
            ->and($result['stdout'])->toBe('')
            ->and(str_contains($result['stderr'], 'MARKO_LSP_MEMORY_LIMIT'))->toBeTrue($result['stderr'])
            ->and(str_contains($result['stderr'], $value))->toBeTrue($result['stderr'])
            ->and(str_contains($result['stderr'], '512M'))->toBeTrue($result['stderr']);
    })->with(['512MB', 'abc', '1.5G', 'M', ' 512M']);

    it('accepts every form of memory limit PHP reads', function (string $value): void {
        writeMarkoLspStub($this->projectDirectory . '/vendor/bin/marko');

        $result = runMarkoLspShim(
            $this->projectDirectory,
            $this->environment + ['MARKO_LSP_MEMORY_LIMIT' => $value],
        );

        expect($result['stdout'])->toBe('lsp:serve --stdio|' . $value, $result['stderr']);
    })->with(['-1', '268435456', '512m', '1G']);

    it('applies the memory limit to a marko binary on PATH', function (): void {
        writeMarkoLspStub($this->projectDirectory . '/pathbin/marko');
        $this->environment['PATH'] = $this->projectDirectory . '/pathbin:' . $this->environment['PATH'];

        $result = runMarkoLspShim(
            $this->projectDirectory,
            $this->environment + ['MARKO_LSP_MEMORY_LIMIT' => '512M'],
        );

        expect($result['stdout'])->toBe('lsp:serve --stdio|512M', $result['stderr']);
    });
});
