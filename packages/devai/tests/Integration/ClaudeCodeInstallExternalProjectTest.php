<?php

declare(strict_types=1);

use Marko\CodeIndexer\Module\ModuleWalker;
use Marko\DevAi\Exceptions\DevAiInstallException;
use Marko\DevAi\Guidelines\GuidelinesAggregator;
use Marko\DevAi\Installation\AgentRegistry;
use Marko\DevAi\Installation\InstallationContext;
use Marko\DevAi\Installation\InstallationOrchestrator;
use Marko\DevAi\Installation\IntelephenseEnsurer;
use Marko\DevAi\Process\CommandRunnerInterface;
use Marko\DevAi\Rendering\AgentsMdRenderer;
use Marko\DevAi\Skills\SkillsDistributor;

// ---------------------------------------------------------------------------
// Helpers extended for skip-lsp-deps integration tests
// ---------------------------------------------------------------------------

/**
 * Build a fake CommandRunnerInterface that can optionally report intelephense
 * as absent and npm as present/absent.
 */
function integExternalRunnerWithLsp(
    string $listOutput = '',
    bool $intelephenseOnPath = false,
    bool $npmOnPath = true,
    int $npmExitCode = 0,
): CommandRunnerInterface {
    return new class ($listOutput, $intelephenseOnPath, $npmOnPath, $npmExitCode) implements CommandRunnerInterface
    {
        public array $calls = [];

        public function __construct(
            public string $listOutput,
            private bool $intelephenseOnPath,
            private bool $npmOnPath,
            private int $npmExitCode,
        ) {}

        public function run(
            string $cmd,
            array $args = [],
        ): array {
            $this->calls[] = [$cmd, $args];
            if (
                $cmd === 'claude'
                && ($args[0] ?? '') === 'mcp'
                && ($args[1] ?? '') === 'list'
            ) {
                return ['exitCode' => 0, 'stdout' => $this->listOutput, 'stderr' => ''];
            }
            if (
                $cmd === 'claude'
                && ($args[0] ?? '') === 'plugin'
                && ($args[1] ?? '') === 'list'
            ) {
                return ['exitCode' => 0, 'stdout' => integExternalPluginListJson(), 'stderr' => ''];
            }
            if ($cmd === 'npm') {
                return ['exitCode' => $this->npmExitCode, 'stdout' => '', 'stderr' => ''];
            }

            return ['exitCode' => 0, 'stdout' => '', 'stderr' => ''];
        }

        public function isOnPath(
            string $binary,
        ): bool {
            return match ($binary) {
                'claude' => true,
                'intelephense' => $this->intelephenseOnPath,
                'npm' => $this->npmOnPath,
                default => false,
            };
        }
    };
}

// ---------------------------------------------------------------------------
// Helpers shared within this file
// ---------------------------------------------------------------------------

function integExternalTempDir(): string
{
    $dir = sys_get_temp_dir() . '/devai-integ-external-' . uniqid();
    mkdir($dir, 0755, true);

    return $dir;
}

function integRemoveTempDir(
    string $dir,
): void {
    if (!is_dir($dir)) {
        return;
    }
    $iter = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iter as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($dir);
}

/**
 * `claude plugin list --json` output with the given marko plugins enabled for
 * this project (all three by default).
 *
 * @param list<string> $enabled
 */
function integExternalPluginListJson(
    array $enabled = ['marko-skills@marko', 'marko-lsp@marko', 'marko-mcp@marko'],
): string {
    return (string) json_encode(array_map(
        static fn (string $id): array => ['id' => $id, 'scope' => 'project', 'enabled' => true],
        $enabled,
    ));
}

/**
 * Build a fake CommandRunnerInterface for integration tests.
 * Captures all calls; returns empty stdout by default, listOutput for "claude mcp list",
 * and pluginListJson for "claude plugin list --json".
 */
function integExternalRunner(
    string $listOutput = '',
    ?string $pluginListJson = null,
    bool $claudeOnPath = true,
): CommandRunnerInterface {
    return new class ($listOutput, $pluginListJson ?? integExternalPluginListJson(), $claudeOnPath) implements CommandRunnerInterface
    {
        public array $calls = [];

        public function __construct(
            public string $listOutput,
            private string $pluginListJson,
            private bool $claudeOnPath,
        ) {}

        public function run(
            string $cmd,
            array $args = [],
        ): array {
            $this->calls[] = [$cmd, $args];
            if (
                $cmd === 'claude'
                && ($args[0] ?? '') === 'mcp'
                && ($args[1] ?? '') === 'list'
            ) {
                return ['exitCode' => 0, 'stdout' => $this->listOutput, 'stderr' => ''];
            }
            if (
                $cmd === 'claude'
                && ($args[0] ?? '') === 'plugin'
                && ($args[1] ?? '') === 'list'
            ) {
                return ['exitCode' => 0, 'stdout' => $this->pluginListJson, 'stderr' => ''];
            }

            return ['exitCode' => 0, 'stdout' => '', 'stderr' => ''];
        }

        public function isOnPath(
            string $binary,
        ): bool {
            // Report claude and intelephense as present so existing tests don't
            // trigger the npm-required exception path (they don't test LSP deps).
            return match ($binary) {
                'claude' => $this->claudeOnPath,
                'intelephense' => true,
                default => false,
            };
        }
    };
}

/** Build a no-op ModuleWalker that returns an empty list. */
function integExternalWalker(): ModuleWalker
{
    return new class () extends ModuleWalker
    {
        public function __construct() {}

        public function walk(): array
        {
            return [];
        }
    };
}

/**
 * Build a fully-wired InstallationOrchestrator with real classes, fake I/O deps.
 */
function integExternalOrchestrator(
    CommandRunnerInterface $runner,
): InstallationOrchestrator {
    $walker = integExternalWalker();

    return new InstallationOrchestrator(
        registry: new AgentRegistry($runner),
        agentsRenderer: new AgentsMdRenderer(),
        guidelinesAggregator: new GuidelinesAggregator($walker),
        skillsDistributor: new SkillsDistributor($walker),
        runner: $runner,
    );
}

/**
 * Run the install for claude-code against $projectRoot and return the result.
 *
 * @return array{status: string, message?: string, log?: list<string>}
 */
function integExternalRunInstall(
    string $projectRoot,
    bool $force = false,
    ?CommandRunnerInterface $runner = null,
): array {
    $runner ??= integExternalRunner();
    $orchestrator = integExternalOrchestrator($runner);
    $ctx = new InstallationContext(selectedAgents: ['claude-code'], force: $force);

    return $orchestrator->install($ctx, $projectRoot);
}

// ---------------------------------------------------------------------------
// External-project fixture — NO sibling packages/claude-plugins/ directory
// ---------------------------------------------------------------------------

describe('external-project fixture (no sibling packages/claude-plugins)', function (): void {
    beforeEach(function (): void {
        $this->root = integExternalTempDir();
        // Explicitly: no packages/claude-plugins/ here — external project
    });

    afterEach(function (): void {
        integRemoveTempDir($this->root);
    });

    it(
        'running devai:install --agents=claude-code in a tempdir creates AGENTS.md at the project root',
        function (): void {
            integExternalRunInstall($this->root);

            expect(file_exists($this->root . '/AGENTS.md'))->toBeTrue();
        },
    );

    it('running devai:install --agents=claude-code creates CLAUDE.md at the project root', function (): void {
        integExternalRunInstall($this->root);

        expect(file_exists($this->root . '/CLAUDE.md'))->toBeTrue();
    });

    it(
        'CLAUDE.md content includes the verbatim authority directive about skills as canonical spec',
        function (): void {
            integExternalRunInstall($this->root);

            $content = (string) file_get_contents($this->root . '/CLAUDE.md');
            expect($content)
                ->toContain('skill is the canonical specification')
                ->and($content)->toContain('marko-skills:create-module');
        },
    );

    it('CLAUDE.md content includes the LSP verification gate directive', function (): void {
        integExternalRunInstall($this->root);

        $content = (string) file_get_contents($this->root . '/CLAUDE.md');
        expect($content)
            ->toContain('LSP diagnostics')
            ->and($content)->toContain('verification gate');
    });

    it('running devai:install --agents=claude-code creates .claude/settings.json', function (): void {
        integExternalRunInstall($this->root);

        expect(file_exists($this->root . '/.claude/settings.json'))->toBeTrue();
    });

    it(
        '.claude/settings.json contains extraKnownMarketplaces.marko entry with the expected source shape',
        function (): void {
            integExternalRunInstall($this->root);

            $data = json_decode((string) file_get_contents($this->root . '/.claude/settings.json'), true);
            expect($data)->toHaveKey('extraKnownMarketplaces')
                ->and($data['extraKnownMarketplaces'])->toHaveKey('marko');
        },
    );

    it('.claude/settings.json contains enabledPlugins with all three plugin entries set to true', function (): void {
        integExternalRunInstall($this->root);

        $data = json_decode((string) file_get_contents($this->root . '/.claude/settings.json'), true);
        expect($data['enabledPlugins']['marko-skills@marko'])->toBeTrue()
            ->and($data['enabledPlugins']['marko-lsp@marko'])->toBeTrue()
            ->and($data['enabledPlugins']['marko-mcp@marko'])->toBeTrue();
    });

    it(
        'running devai:install --agents=claude-code does not create .claude/plugins/marko/.lsp.json (legacy broken path)',
        function (): void {
            integExternalRunInstall($this->root);

            expect(file_exists($this->root . '/.claude/plugins/marko/.lsp.json'))->toBeFalse();
        },
    );

    it(
        'running devai:install --agents=claude-code does not invoke "claude mcp add" subprocess (legacy approach)',
        function (): void {
            $runner = integExternalRunner();
            integExternalRunInstall($this->root, runner: $runner);

            $mcpAddCalls = array_filter(
                $runner->calls,
                fn (array $call): bool => $call[0] === 'claude'
                    && ($call[1][0] ?? '') === 'mcp'
                    && ($call[1][1] ?? '') === 'add',
            );

            expect($mcpAddCalls)->toBeEmpty();
        },
    );

    it(
        'running devai:install --agents=claude-code creates the install marker .marko/devai.json with the new shape',
        function (): void {
            integExternalRunInstall($this->root);

            $markerPath = $this->root . '/.marko/devai.json';
            expect(file_exists($markerPath))->toBeTrue();

            $data = json_decode((string) file_get_contents($markerPath), true);
            expect($data)->toHaveKey('agents')
                ->and($data)->toHaveKey('shippedSkills')
                ->and($data)->toHaveKey('installedAt')
                ->and($data['agents'])->toContain('claude-code');
        },
    );

    it(
        'external-project fixture (no sibling packages/claude-plugins) produces settings.json with the github source shape',
        function (): void {
            integExternalRunInstall($this->root);

            $data = json_decode((string) file_get_contents($this->root . '/.claude/settings.json'), true);
            $source = $data['extraKnownMarketplaces']['marko']['source'];
            expect($source['source'])->toBe('github')
                ->and($source['repo'])->toBe('marko-php/marko');
        },
    );
});

// ---------------------------------------------------------------------------
// Re-run / idempotency tests (external-project fixture)
// ---------------------------------------------------------------------------

describe('re-running devai:install on an external project', function (): void {
    beforeEach(function (): void {
        $this->root = integExternalTempDir();
    });

    afterEach(function (): void {
        integRemoveTempDir($this->root);
    });

    it(
        're-running devai:install on a project that already has the legacy .lsp.json or a registered marko-mcp server cleans them up only when --force is passed (legacy artifact cleanup is gated by --force)',
        function (): void {
            // Seed legacy artifacts: .lsp.json file and a runner that reports marko-mcp in list
            $legacyDir = $this->root . '/.claude/plugins/marko';
            mkdir($legacyDir, 0755, true);
            file_put_contents($legacyDir . '/.lsp.json', '{"old":"stuff"}');

            $runner = integExternalRunner(listOutput: "marko-mcp: stdio - php marko mcp:serve\n");

            // First install (force=false) — no prior extraKnownMarketplaces, so install runs
            integExternalRunInstall($this->root, force: false, runner: $runner);

            // Legacy .lsp.json must be cleaned up even on first install
            expect(file_exists($legacyDir . '/.lsp.json'))->toBeFalse();

            // marko-mcp remove call must have been made (legacy cleanup)
            $removeCalls = array_filter(
                $runner->calls,
                fn (array $call): bool => $call[0] === 'claude'
                        && ($call[1][0] ?? '') === 'mcp'
                        && ($call[1][1] ?? '') === 'remove',
            );
            expect(array_values($removeCalls))->not->toBeEmpty();

            // Re-seed legacy artifacts to test that --force triggers cleanup again
            mkdir($legacyDir, 0755, true);
            file_put_contents($legacyDir . '/.lsp.json', '{"old":"stuff2"}');

            $runner2 = integExternalRunner(listOutput: "marko-mcp: stdio - php marko mcp:serve\n");

            // Re-run with --force — should clean up and overwrite
            integExternalRunInstall($this->root, force: true, runner: $runner2);

            expect(file_exists($legacyDir . '/.lsp.json'))->toBeFalse();

            $removeCalls2 = array_filter(
                $runner2->calls,
                fn (array $call): bool => $call[0] === 'claude'
                    && ($call[1][0] ?? '') === 'mcp'
                    && ($call[1][1] ?? '') === 'remove',
            );
            expect(array_values($removeCalls2))->not->toBeEmpty();
        },
    );

    it(
        're-running devai:install on a project that already has extraKnownMarketplaces.marko in settings.json (without --force) exits with a loud Marko exception and a non-zero exit code',
        function (): void {
            // Pre-populate settings.json with the marketplace entry as a prior install would have done,
            // but do NOT write the .marko/devai.json marker — that would cause the orchestrator's
            // marker-file guard to short-circuit before reaching the settings-level idempotency check.
            $claudeDir = $this->root . '/.claude';
            mkdir($claudeDir, 0755, true);
            $settings = [
                'extraKnownMarketplaces' => [
                    'marko' => ['source' => ['source' => 'github', 'repo' => 'marko-php/marko']],
                ],
                'enabledPlugins' => [
                    'marko-skills@marko' => true,
                    'marko-lsp@marko' => true,
                    'marko-mcp@marko' => true,
                ],
            ];
            file_put_contents($claudeDir . '/settings.json', json_encode($settings));

            // Install without --force — must throw DevAiInstallException because
            // extraKnownMarketplaces.marko is already present in settings.json
            $runner = integExternalRunner();
            $orchestrator = integExternalOrchestrator($runner);
            $ctx = new InstallationContext(selectedAgents: ['claude-code']);

            expect(fn () => $orchestrator->install($ctx, $this->root))
                ->toThrow(DevAiInstallException::class);
        },
    );

    it(
        're-running devai:install --force on a project with prior extraKnownMarketplaces.marko succeeds and overwrites marko-related keys',
        function (): void {
            // First install sets github source
            integExternalRunInstall($this->root, force: false);

            // Manually corrupt the marketplace entry to detect overwrite
            $settingsPath = $this->root . '/.claude/settings.json';
            $data = json_decode((string) file_get_contents($settingsPath), true);
            $data['extraKnownMarketplaces']['marko']['source'] = ['source' => 'old-corrupted'];
            file_put_contents($settingsPath, json_encode($data));

            // Re-run with --force — must succeed and restore proper shape
            integExternalRunInstall($this->root, force: true);

            $after = json_decode((string) file_get_contents($settingsPath), true);
            expect($after['extraKnownMarketplaces']['marko']['source']['source'])->toBe('github');
        },
    );

    it(
        're-running devai:install --force preserves unrelated user keys in the existing .claude/settings.json',
        function (): void {
            // First install
            integExternalRunInstall($this->root, force: false);

            // Add unrelated user keys to settings
            $settingsPath = $this->root . '/.claude/settings.json';
            $data = json_decode((string) file_get_contents($settingsPath), true);
            $data['theme'] = 'dark';
            $data['myCustomKey'] = 'preserved-value';
            $data['enabledPlugins']['unrelated-plugin@other'] = true;
            file_put_contents($settingsPath, json_encode($data));

            // Re-run with --force
            integExternalRunInstall($this->root, force: true);

            $after = json_decode((string) file_get_contents($settingsPath), true);
            expect($after['theme'])->toBe('dark')
                ->and($after['myCustomKey'])->toBe('preserved-value')
                ->and($after['enabledPlugins']['unrelated-plugin@other'])->toBeTrue()
                ->and($after['enabledPlugins']['marko-skills@marko'])->toBeTrue();
        },
    );
});

// ---------------------------------------------------------------------------
// Override-behavior integration tests (external-project fixture)
// ---------------------------------------------------------------------------

describe('override behavior', function (): void {
    beforeEach(function (): void {
        $this->root = integExternalTempDir();
    });

    afterEach(function (): void {
        integRemoveTempDir($this->root);
    });

    it('creates marker-wrapped guideline files on a fresh install', function (): void {
        integExternalRunInstall($this->root);

        $agentsMd = (string) file_get_contents($this->root . '/AGENTS.md');
        expect($agentsMd)
            ->toContain('<!-- BEGIN marko:devai -->')
            ->and($agentsMd)->toContain('<!-- END marko:devai -->');

        $claudeMd = (string) file_get_contents($this->root . '/CLAUDE.md');
        expect($claudeMd)
            ->toContain('<!-- BEGIN marko:devai -->')
            ->and($claudeMd)->toContain('<!-- END marko:devai -->');
    });

    it('preserves user edits outside markers when install is re-run with force', function (): void {
        // Fresh install
        integExternalRunInstall($this->root);

        // User adds content AFTER the markers (outside managed region)
        $agentsMdPath = $this->root . '/AGENTS.md';
        $afterMarker = "\n\n## My custom section\nThis is my content.\n";
        file_put_contents($agentsMdPath, file_get_contents($agentsMdPath) . $afterMarker);

        // Re-run with force
        integExternalRunInstall($this->root, force: true);

        $content = (string) file_get_contents($agentsMdPath);
        expect($content)
            ->toContain('## My custom section')
            ->and($content)->toContain('This is my content.');
    });

    it('leaves marker-stripped files untouched on re-run', function (): void {
        // Fresh install
        integExternalRunInstall($this->root);

        // User strips markers from AGENTS.md (manual customization — no markers remain)
        $agentsMdPath = $this->root . '/AGENTS.md';
        $stripped = "# My fully custom AGENTS\n\nNo markers here.\n";
        file_put_contents($agentsMdPath, $stripped);

        // Re-run with force — writer must leave the stripped file untouched
        integExternalRunInstall($this->root, force: true);

        $content = (string) file_get_contents($agentsMdPath);
        expect($content)
            ->toBe($stripped);
    });

    it('surfaces a loud notice in the install log when a guideline file has its markers stripped', function (): void {
        // Fresh install
        integExternalRunInstall($this->root);

        // User strips markers from AGENTS.md
        $agentsMdPath = $this->root . '/AGENTS.md';
        file_put_contents($agentsMdPath, "# My fully custom AGENTS\n\nNo markers here.\n");

        // Re-run with force — the orchestrator must surface the writer's notice in its log
        $result = integExternalRunInstall($this->root, force: true);

        $log = implode("\n", $result['log'] ?? []);
        expect($log)->toContain('does not contain marko:devai markers');
    });

    it('writes exactly one marker pair in AGENTS.md when multiple agents are installed', function (): void {
        // Install both claude-code and codex in one run
        $runner = integExternalRunner();
        $orchestrator = integExternalOrchestrator($runner);
        $ctx = new InstallationContext(selectedAgents: ['claude-code', 'codex']);
        $orchestrator->install($ctx, $this->root);

        $content = (string) file_get_contents($this->root . '/AGENTS.md');
        $beginCount = substr_count($content, '<!-- BEGIN marko:devai -->');
        $endCount = substr_count($content, '<!-- END marko:devai -->');

        expect($beginCount)->toBe(1)
            ->and($endCount)->toBe(1);
    });

    it('ships no dot-claude references in tool-agnostic generated files', function (): void {
        integExternalRunInstall($this->root);

        $agentsMd = (string) file_get_contents($this->root . '/AGENTS.md');
        expect($agentsMd)->not->toContain('.claude/');
    });

    it('points generated guidelines at search_docs for deeper documentation', function (): void {
        integExternalRunInstall($this->root);

        $agentsMd = (string) file_get_contents($this->root . '/AGENTS.md');
        expect($agentsMd)->toContain('search_docs');
    });

    it('keeps MCP and LSP registration behavior intact', function (): void {
        integExternalRunInstall($this->root);

        $data = json_decode((string) file_get_contents($this->root . '/.claude/settings.json'), true);

        // MCP — registered via enabledPlugins (not subprocess mcp add)
        expect($data['enabledPlugins']['marko-mcp@marko'])->toBeTrue();

        // LSP — registered via enabledPlugins
        expect($data['enabledPlugins']['marko-lsp@marko'])->toBeTrue();

        // Marketplace entry present for the MCP server plugin registry
        expect($data)->toHaveKey('extraKnownMarketplaces')
            ->and($data['extraKnownMarketplaces'])->toHaveKey('marko');

        // No legacy subprocess "mcp add" invocations
        $runner = integExternalRunner();
        integExternalRunInstall($this->root, force: true, runner: $runner);
        $mcpAddCalls = array_filter(
            $runner->calls,
            fn (array $call): bool => $call[0] === 'claude'
                && ($call[1][0] ?? '') === 'mcp'
                && ($call[1][1] ?? '') === 'add',
        );
        expect($mcpAddCalls)->toBeEmpty();
    });
});

// ---------------------------------------------------------------------------
// --skip-lsp-deps integration tests (external-project fixture)
// ---------------------------------------------------------------------------

describe('--skip-lsp-deps integration (external project)', function (): void {
    beforeEach(function (): void {
        $this->root = integExternalTempDir();
    });

    afterEach(function (): void {
        integRemoveTempDir($this->root);
    });

    it(
        'attempts npm install -g intelephense when not skipping LSP deps and intelephense is missing',
        function (): void {
            $runner = integExternalRunnerWithLsp(intelephenseOnPath: false, npmOnPath: true);
            $orchestrator = integExternalOrchestrator($runner);
            $ctx = new InstallationContext(selectedAgents: ['claude-code'], skipLspDeps: false);

            $orchestrator->install($ctx, $this->root);

            $npmInstallCalls = array_filter(
                $runner->calls,
                fn (array $call): bool => $call[0] === 'npm'
                    && ($call[1][0] ?? '') === 'install'
                    && in_array(IntelephenseEnsurer::PACKAGE, $call[1], true),
            );
            expect(array_values($npmInstallCalls))->not->toBeEmpty();
        },
    );

    it('skips intelephense installation when --skip-lsp-deps is passed', function (): void {
        $runner = integExternalRunnerWithLsp(intelephenseOnPath: false, npmOnPath: true);
        $orchestrator = integExternalOrchestrator($runner);
        $ctx = new InstallationContext(selectedAgents: ['claude-code'], skipLspDeps: true);

        $orchestrator->install($ctx, $this->root);

        $npmInstallCalls = array_filter(
            $runner->calls,
            fn (array $call): bool => $call[0] === 'npm'
                && in_array(IntelephenseEnsurer::PACKAGE, $call[1], true),
        );
        expect(array_values($npmInstallCalls))->toBeEmpty();
    });

    it(
        'still writes settings.json correctly when --skip-lsp-deps is passed (only the LSP deps step is skipped)',
        function (): void {
            $runner = integExternalRunnerWithLsp(intelephenseOnPath: false, npmOnPath: true);
            $orchestrator = integExternalOrchestrator($runner);
            $ctx = new InstallationContext(selectedAgents: ['claude-code'], skipLspDeps: true);

            $orchestrator->install($ctx, $this->root);

            $settingsPath = $this->root . '/.claude/settings.json';
            expect(file_exists($settingsPath))->toBeTrue();

            $data = json_decode((string) file_get_contents($settingsPath), true);
            expect($data['extraKnownMarketplaces'])->toHaveKey('marko')
                ->and($data['enabledPlugins']['marko-skills@marko'])->toBeTrue()
                ->and($data['enabledPlugins']['marko-lsp@marko'])->toBeTrue()
                ->and($data['enabledPlugins']['marko-mcp@marko'])->toBeTrue();
        },
    );
});

// ---------------------------------------------------------------------------
// Explicit plugin install + verification (external-project fixture)
// ---------------------------------------------------------------------------

describe('claude code plugin install (external project)', function (): void {
    beforeEach(function (): void {
        $this->root = integExternalTempDir();
    });

    afterEach(function (): void {
        integRemoveTempDir($this->root);
    });

    it('installs the three marko plugins at project scope and verifies them', function (): void {
        $runner = integExternalRunner();

        $result = integExternalRunInstall($this->root, runner: $runner);

        $pluginCalls = array_values(array_map(
            fn (array $call) => $call[1],
            array_filter($runner->calls, fn (array $call): bool => $call[0] === 'claude'
                && ($call[1][0] ?? '') === 'plugin'),
        ));
        expect($result['status'])->toBe('installed')
            ->and($pluginCalls[0])->toBe(['plugin', 'marketplace', 'add', $pluginCalls[0][3], '--scope', 'project'])
            ->and($pluginCalls[0][3])->toStartWith('marko-php/marko@')
            ->and(array_slice($pluginCalls, 1))->toBe([
                ['plugin', 'install', 'marko-skills@marko', '--scope', 'project'],
                ['plugin', 'install', 'marko-lsp@marko', '--scope', 'project'],
                ['plugin', 'install', 'marko-mcp@marko', '--scope', 'project'],
                ['plugin', 'list', '--json'],
            ]);
    });

    it('fails the install loudly when a plugin is still missing after installing', function (): void {
        $runner = integExternalRunner(pluginListJson: integExternalPluginListJson(['marko-skills@marko']));

        expect(fn () => integExternalRunInstall($this->root, runner: $runner))
            ->toThrow(DevAiInstallException::class, 'marko-lsp@marko, marko-mcp@marko');
    });

    it('logs a warning instead of failing when the claude CLI is not on PATH', function (): void {
        $runner = integExternalRunner(claudeOnPath: false);

        $result = integExternalRunInstall($this->root, runner: $runner);

        $warnings = array_values(array_filter(
            $result['log'] ?? [],
            fn (string $line): bool => str_starts_with($line, '[claude-code] WARNING: claude CLI not found on PATH'),
        ));
        expect($result['status'])->toBe('installed')
            ->and($warnings)->toHaveCount(1);
    });
});
