<?php

declare(strict_types=1);

use Marko\CodeIndexer\ValueObject\ModuleInfo;
use Marko\DevAi\Agents\CodexAgent;
use Marko\DevAi\Agents\GeminiCliAgent;
use Marko\DevAi\Contract\AgentInterface;
use Marko\DevAi\Exceptions\DevAiInstallException;
use Marko\DevAi\Guidelines\GuidelinesAggregator;
use Marko\DevAi\Installation\AgentRegistry;
use Marko\DevAi\Installation\InstallationContext;
use Marko\DevAi\Installation\InstallationOrchestrator;
use Marko\DevAi\Process\CommandRunnerInterface;
use Marko\DevAi\Rendering\AgentsMdRenderer;
use Marko\DevAi\Skills\SkillsDistributor;
use Marko\DevAi\Writing\GuidelinesWriter;

/**
 * An AgentInterface spy: records the context and root it was installed with.
 */
function makeInstallSpyAgent(
    bool $installed = false,
): AgentInterface {
    return new class ($installed) implements AgentInterface
    {
        public ?InstallationContext $installedCtx = null;

        public ?string $installedRoot = null;

        public int $installCount = 0;

        public function __construct(private readonly bool $installed) {}

        public function name(): string
        {
            return 'test-agent';
        }

        public function displayName(): string
        {
            return 'Test Agent';
        }

        public function isInstalled(): bool
        {
            return $this->installed;
        }

        public function install(
            InstallationContext $ctx,
            string $projectRoot,
        ): void {
            $this->installedCtx = $ctx;
            $this->installedRoot = $projectRoot;
            $this->installCount++;
        }
    };
}

/** @param array<string, AgentInterface> $agents */
function makeInstallRegistry(
    array $agents,
): AgentRegistry {
    return new class (devaiRunner(), $agents) extends AgentRegistry
    {
        /** @param array<string, AgentInterface> $agentMap */
        public function __construct(
            CommandRunnerInterface $runner,
            private readonly array $agentMap,
        ) {
            parent::__construct($runner);
        }

        public function all(
            string $projectRoot,
        ): array {
            return $this->agentMap;
        }
    };
}

/** A CommandRunner that records every call as [$command, $args]. */
function makeRecordingRunner(): CommandRunnerInterface
{
    return new class () implements CommandRunnerInterface
    {
        /** @var list<array{string, list<string>}> */
        public array $calls = [];

        public function run(
            string $command,
            array $args = [],
        ): array {
            $this->calls[] = [$command, $args];

            return ['exitCode' => 0, 'stdout' => '', 'stderr' => ''];
        }

        public function isOnPath(
            string $binary,
        ): bool {
            return false;
        }
    };
}

function makeInstallOrchestrator(
    AgentRegistry $registry,
    string $devaiRoot = '/dev/null',
    ?CommandRunnerInterface $runner = null,
): InstallationOrchestrator {
    $walker = devaiWalker();

    return new InstallationOrchestrator(
        registry: $registry,
        agentsRenderer: new AgentsMdRenderer(),
        guidelinesAggregator: new GuidelinesAggregator($walker, $devaiRoot),
        skillsDistributor: new SkillsDistributor($walker, $devaiRoot),
        runner: $runner ?? makeRecordingRunner(),
    );
}

beforeEach(function (): void {
    $this->tempRoot = devaiTempDir();
});

afterEach(function (): void {
    devaiRemoveDir($this->tempRoot);
});

it('writes a marker on successful install', function (): void {
    $agent = makeInstallSpyAgent(installed: true);
    $orchestrator = makeInstallOrchestrator(makeInstallRegistry(['test-agent' => $agent]));

    $result = $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    expect($result['status'])->toBe('installed');

    $marker = json_decode((string) file_get_contents($this->tempRoot . '/.marko/devai.json'), true);
    expect($marker['agents'])->toBe(['test-agent'])
        ->and($marker)->toHaveKey('installedAt')
        ->and($marker)->not->toHaveKey('docsDriver');
});

it('writes or updates .gitignore entries for generated files if user opts in', function (): void {
    $orchestrator = makeInstallOrchestrator(
        makeInstallRegistry(['test-agent' => makeInstallSpyAgent(installed: true)]),
    );

    $orchestrator->install(
        new InstallationContext(selectedAgents: ['test-agent'], updateGitignore: true),
        $this->tempRoot,
    );

    $contents = (string) file_get_contents($this->tempRoot . '/.gitignore');
    expect($contents)->toContain('# marko/devai generated files')
        ->and($contents)->toContain('.marko/');
});

it('does not write .gitignore when user does not opt in', function (): void {
    $orchestrator = makeInstallOrchestrator(
        makeInstallRegistry(['test-agent' => makeInstallSpyAgent(installed: true)]),
    );

    $orchestrator->install(
        new InstallationContext(selectedAgents: ['test-agent'], updateGitignore: false),
        $this->tempRoot,
    );

    expect(file_exists($this->tempRoot . '/.gitignore'))->toBeFalse();
});

it('does not duplicate .gitignore entries on repeated installs', function (): void {
    $orchestrator = makeInstallOrchestrator(
        makeInstallRegistry(['test-agent' => makeInstallSpyAgent(installed: true)]),
    );

    $orchestrator->install(
        new InstallationContext(selectedAgents: ['test-agent'], updateGitignore: true),
        $this->tempRoot,
    );
    $orchestrator->install(
        new InstallationContext(selectedAgents: ['test-agent'], force: true, updateGitignore: true),
        $this->tempRoot,
    );

    $contents = (string) file_get_contents($this->tempRoot . '/.gitignore');
    expect(substr_count($contents, '.marko/'))->toBe(1);
});

it('writes .marko/devai.json on successful install capturing selected agents', function (): void {
    $orchestrator = makeInstallOrchestrator(makeInstallRegistry([
        'claude-code' => makeInstallSpyAgent(installed: true),
        'codex' => makeInstallSpyAgent(installed: true),
    ]));

    $orchestrator->install(new InstallationContext(selectedAgents: ['claude-code', 'codex']), $this->tempRoot);

    $marker = json_decode((string) file_get_contents($this->tempRoot . '/.marko/devai.json'), true);
    expect($marker['agents'])->toBe(['claude-code', 'codex'])
        ->and($marker)->toHaveKey('installedAt')
        ->and($marker)->toHaveKey('shippedSkills')
        ->and($marker['shippedSkills'])->toBeArray()
        ->and($marker)->not->toHaveKey('docsDriver');
});

it('passes previously-shipped skills from the prior marker to each agent on update', function (): void {
    mkdir($this->tempRoot . '/.marko', 0755, true);
    file_put_contents(
        $this->tempRoot . '/.marko/devai.json',
        json_encode([
            'agents' => ['test-agent'],
            'shippedSkills' => ['.agents/skills' => ['old-skill', 'still-here']],
            'installedAt' => '2026-01-01T00:00:00+00:00',
        ]),
    );

    $agent = makeInstallSpyAgent(installed: true);
    $orchestrator = makeInstallOrchestrator(makeInstallRegistry(['test-agent' => $agent]));

    $orchestrator->install(
        new InstallationContext(selectedAgents: ['test-agent'], force: true),
        $this->tempRoot,
    );

    expect($agent->installedCtx->previouslyShipped)->toBe(['.agents/skills' => ['old-skill', 'still-here']]);

    $newMarker = json_decode((string) file_get_contents($this->tempRoot . '/.marko/devai.json'), true);
    expect($newMarker)->toHaveKey('shippedSkills')
        ->and($newMarker['shippedSkills'])->toBe(['.agents/skills' => ['old-skill', 'still-here']]);
});

it('treats first install as having no previously-shipped skills', function (): void {
    $agent = makeInstallSpyAgent(installed: true);
    $orchestrator = makeInstallOrchestrator(makeInstallRegistry(['test-agent' => $agent]));

    $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    expect($agent->installedCtx->previouslyShipped)->toBeEmpty();
});

it('supports a --force flag to re-run from scratch (overwrites all generated files)', function (): void {
    mkdir($this->tempRoot . '/.marko', 0755, true);
    file_put_contents($this->tempRoot . '/.marko/devai.json', json_encode(['agents' => ['claude-code']]));

    $orchestrator = makeInstallOrchestrator(makeInstallRegistry([
        'claude-code' => makeInstallSpyAgent(installed: true),
    ]));

    $result = $orchestrator->install(new InstallationContext(selectedAgents: ['claude-code']), $this->tempRoot);
    expect($result['status'])->toBe('skipped');

    $result = $orchestrator->install(
        new InstallationContext(selectedAgents: ['claude-code'], force: true),
        $this->tempRoot,
    );
    expect($result['status'])->toBe('installed');

    $marker = json_decode((string) file_get_contents($this->tempRoot . '/.marko/devai.json'), true);
    expect($marker['agents'])->toBe(['claude-code']);
});

it('detects a prior install and early-exits pointing the user to devai:update', function (): void {
    mkdir($this->tempRoot . '/.marko', 0755, true);
    file_put_contents($this->tempRoot . '/.marko/devai.json', json_encode(['agents' => ['test-agent']]));

    $orchestrator = makeInstallOrchestrator(
        makeInstallRegistry(['test-agent' => makeInstallSpyAgent(installed: true)]),
    );

    $result = $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    expect($result['status'])->toBe('skipped')
        ->and($result['message'])->toContain('devai:update');
});

it('prints a per-agent install summary', function (): void {
    $agent = makeInstallSpyAgent(installed: true);
    $orchestrator = makeInstallOrchestrator(makeInstallRegistry(['test-agent' => $agent]));

    $result = $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    expect($result['status'])->toBe('installed')
        ->and($result['log'])->toBeArray()
        ->and($result['log'])->not->toBeEmpty()
        ->and(implode("\n", $result['log']))->toContain('[test-agent] configured');
});

it('streams live progress messages to the supplied callback before each slow step runs', function (): void {
    $agent = makeInstallSpyAgent(installed: true);
    $orchestrator = makeInstallOrchestrator(makeInstallRegistry(['test-agent' => $agent]));

    $messages = [];
    $orchestrator->install(
        new InstallationContext(selectedAgents: ['test-agent']),
        $this->tempRoot,
        function (string $message) use (&$messages): void {
            $messages[] = $message;
        },
    );

    $joined = implode("\n", $messages);
    expect($joined)->toContain('Configuring agent: test-agent')
        ->and($joined)->toContain('Running marko discovery:cache')
        ->and($joined)->toContain('Running marko indexer:rebuild');
});

it('treats the progress callback as optional and installs without one', function (): void {
    $agent = makeInstallSpyAgent(installed: true);
    $orchestrator = makeInstallOrchestrator(makeInstallRegistry(['test-agent' => $agent]));

    $result = $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    expect($result['status'])->toBe('installed');
});

it('invokes install() once per selected agent', function (): void {
    $agent = makeInstallSpyAgent(installed: true);
    $orchestrator = makeInstallOrchestrator(makeInstallRegistry(['test-agent' => $agent]));

    $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    expect($agent->installCount)->toBe(1)
        ->and($agent->installedRoot)->toBe($this->tempRoot);
});

it('builds the MCP registration using the absolute path to vendor/bin/marko', function (): void {
    // Regression: registering `php marko mcp:serve` blew up at spawn time because
    // there is no `marko` file at the project root — the binary lives in
    // vendor/bin/marko. Agents spawn the MCP server with no PATH guarantee and
    // no guarantee about cwd, so the registration must use an absolute path.
    $agent = makeInstallSpyAgent(installed: true);
    $orchestrator = makeInstallOrchestrator(makeInstallRegistry(['test-agent' => $agent]));

    $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    $mcpReg = $agent->installedCtx->mcpRegistration;
    expect($mcpReg->command)->toBe($this->tempRoot . '/vendor/bin/marko')
        ->and($mcpReg->args)->toBe(['mcp:serve']);
});

it('runs docs-fts:build during install when marko/docs-fts is in vendor', function (): void {
    mkdir($this->tempRoot . '/vendor/marko/docs-fts', 0755, true);
    mkdir($this->tempRoot . '/vendor/marko/docs', 0755, true);
    file_put_contents(
        $this->tempRoot . '/vendor/marko/docs/known-drivers.php',
        '<?php return [\'marko/docs-fts\' => \'FTS driver (recommended; fast full-text search)\'];',
    );

    $runner = makeRecordingRunner();
    $orchestrator = makeInstallOrchestrator(
        makeInstallRegistry(['test-agent' => makeInstallSpyAgent(installed: true)]),
        runner: $runner,
    );

    $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    $buildCall = array_find(
        $runner->calls,
        fn ($call) => in_array('docs-fts:build', $call[1], true),
    );

    expect($buildCall)->not->toBeNull()
        ->and($buildCall[0])->toBe($this->tempRoot . '/vendor/bin/marko');
});

it('skips the docs index build when no driver is installed', function (): void {
    $runner = makeRecordingRunner();
    $orchestrator = makeInstallOrchestrator(
        makeInstallRegistry(['test-agent' => makeInstallSpyAgent(installed: true)]),
        runner: $runner,
    );

    $result = $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    $buildCommands = array_map(fn ($c) => $c[1][0] ?? null, $runner->calls);

    // A bare install is valid — but it should tell the user how to enable search.
    expect($buildCommands)->not->toContain('docs-fts:build')
        ->and(implode("\n", $result['log'] ?? []))->toContain('no search driver installed');
});

it('records a helpful log line when the docs index build fails', function (): void {
    mkdir($this->tempRoot . '/vendor/marko/docs-fts', 0755, true);
    mkdir($this->tempRoot . '/vendor/marko/docs', 0755, true);
    file_put_contents(
        $this->tempRoot . '/vendor/marko/docs/known-drivers.php',
        '<?php return [\'marko/docs-fts\' => \'FTS driver (recommended; fast full-text search)\'];',
    );

    $runner = new class () implements CommandRunnerInterface
    {
        public function run(
            string $command,
            array $args = [],
        ): array {
            return ['exitCode' => 1, 'stdout' => '', 'stderr' => 'permission denied writing index'];
        }

        public function isOnPath(
            string $binary,
        ): bool {
            return false;
        }
    };

    $orchestrator = makeInstallOrchestrator(
        makeInstallRegistry(['test-agent' => makeInstallSpyAgent(installed: true)]),
        runner: $runner,
    );

    $result = $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    $log = implode("\n", $result['log'] ?? []);
    expect($log)->toContain('docs-fts')
        ->and($log)->toContain('build failed')
        ->and($log)->toContain('permission denied');
});

it('surfaces a loud notice in the install log when a guideline file has its markers stripped', function (): void {
    // Create a guideline file with markers stripped (no markers)
    file_put_contents($this->tempRoot . '/AGENTS.md', "# My custom AGENTS\n\nNo markers here.\n");

    // Use a spy agent that writes to AGENTS.md via the real GuidelinesWriter path
    // We simulate the stripped-markers scenario by having a pre-existing file without markers
    // and an agent that calls GuidelinesWriter::write() on it.
    $writingAgent = new readonly class ($this->tempRoot) implements AgentInterface
    {
        public function __construct(private string $root) {}

        public function name(): string
        {
            return 'writing-agent';
        }

        public function displayName(): string
        {
            return 'Writing Agent';
        }

        public function isInstalled(): bool
        {
            return true;
        }

        public function install(
            InstallationContext $ctx,
            string $projectRoot,
        ): void {
            GuidelinesWriter::write($projectRoot . '/AGENTS.md', 'new content');
        }
    };

    $orchestrator = makeInstallOrchestrator(makeInstallRegistry(['writing-agent' => $writingAgent]));

    $result = $orchestrator->install(new InstallationContext(selectedAgents: ['writing-agent']), $this->tempRoot);

    $log = implode("\n", $result['log'] ?? []);
    expect($log)->toContain('does not contain marko:devai markers');
});

it('detects installed agents and filters out missing ones', function (): void {
    $registry = makeInstallRegistry([
        'installed-agent' => makeInstallSpyAgent(installed: true),
        'missing-agent' => makeInstallSpyAgent(installed: false),
    ]);

    $detected = array_keys(array_filter($registry->all($this->tempRoot), fn ($a) => $a->isInstalled()));

    expect($detected)->toBe(['installed-agent']);
});

it('builds the index for the installed docs driver resolved from the registry', function (): void {
    mkdir($this->tempRoot . '/vendor/marko/docs-vec', 0755, true);
    mkdir($this->tempRoot . '/vendor/marko/docs', 0755, true);
    file_put_contents(
        $this->tempRoot . '/vendor/marko/docs/known-drivers.php',
        '<?php return [\'marko/docs-vec\' => \'Vector driver (recommended; semantic search)\'];',
    );

    $runner = makeRecordingRunner();
    $orchestrator = makeInstallOrchestrator(
        makeInstallRegistry(['test-agent' => makeInstallSpyAgent(installed: true)]),
        runner: $runner,
    );

    $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    $buildCall = array_find(
        $runner->calls,
        fn ($call) => in_array('docs-vec:build', $call[1], true),
    );

    expect($buildCall)->not->toBeNull()
        ->and($buildCall[0])->toBe($this->tempRoot . '/vendor/bin/marko');
});

it('logs the install hint when no docs driver is installed', function (): void {
    $runner = makeRecordingRunner();
    $orchestrator = makeInstallOrchestrator(
        makeInstallRegistry(['test-agent' => makeInstallSpyAgent(installed: true)]),
        runner: $runner,
    );

    $result = $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    expect(implode("\n", $result['log'] ?? []))->toContain('no search driver installed');
});

it('records a helpful log line when the docs index build fails for the resolved driver', function (): void {
    mkdir($this->tempRoot . '/vendor/marko/docs-vec', 0755, true);
    mkdir($this->tempRoot . '/vendor/marko/docs', 0755, true);
    file_put_contents(
        $this->tempRoot . '/vendor/marko/docs/known-drivers.php',
        '<?php return [\'marko/docs-vec\' => \'Vector driver (recommended; semantic search)\'];',
    );

    $runner = new class () implements CommandRunnerInterface
    {
        public function run(
            string $command,
            array $args = [],
        ): array {
            return ['exitCode' => 1, 'stdout' => '', 'stderr' => 'disk full'];
        }

        public function isOnPath(
            string $binary,
        ): bool {
            return false;
        }
    };

    $orchestrator = makeInstallOrchestrator(
        makeInstallRegistry(['test-agent' => makeInstallSpyAgent(installed: true)]),
        runner: $runner,
    );

    $result = $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    $log = implode("\n", $result['log'] ?? []);
    expect($log)->toContain('docs-vec')
        ->and($log)->toContain('build failed')
        ->and($log)->toContain('disk full');
});

it('logs the failed docs index build with its stderr', function (): void {
    mkdir($this->tempRoot . '/vendor/marko/docs-fts', 0755, true);
    mkdir($this->tempRoot . '/vendor/marko/docs', 0755, true);
    file_put_contents(
        $this->tempRoot . '/vendor/marko/docs/known-drivers.php',
        '<?php return [\'marko/docs-fts\' => \'FTS driver (recommended; fast full-text search)\'];',
    );

    $runner = new class () implements CommandRunnerInterface
    {
        public function run(
            string $command,
            array $args = [],
        ): array {
            return in_array('docs-fts:build', $args, true)
                ? ['exitCode' => 1, 'stdout' => '', 'stderr' => 'index is locked']
                : ['exitCode' => 0, 'stdout' => '', 'stderr' => ''];
        }

        public function isOnPath(
            string $binary,
        ): bool {
            return false;
        }
    };

    $orchestrator = makeInstallOrchestrator(
        makeInstallRegistry(['test-agent' => makeInstallSpyAgent(installed: true)]),
        runner: $runner,
    );

    $result = $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    expect($result['log'])
        ->toContain('[docs-fts] index build failed (index is locked) — re-run `marko docs-fts:build` manually')
        ->not->toContain('[docs-fts] built docs search index');
});

it('logs the built docs index without a hint when the build succeeds', function (): void {
    mkdir($this->tempRoot . '/vendor/marko/docs-fts', 0755, true);
    mkdir($this->tempRoot . '/vendor/marko/docs', 0755, true);
    file_put_contents(
        $this->tempRoot . '/vendor/marko/docs/known-drivers.php',
        '<?php return [\'marko/docs-fts\' => \'FTS driver (recommended; fast full-text search)\'];',
    );

    $orchestrator = makeInstallOrchestrator(
        makeInstallRegistry(['test-agent' => makeInstallSpyAgent(installed: true)]),
    );

    $result = $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    expect($result['log'])->toContain('[docs-fts] built docs search index');
});

it('runs discovery:cache during install', function (): void {
    $runner = makeRecordingRunner();
    $orchestrator = makeInstallOrchestrator(
        makeInstallRegistry(['test-agent' => makeInstallSpyAgent(installed: true)]),
        runner: $runner,
    );

    $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    $cacheCall = array_find(
        $runner->calls,
        fn ($call) => in_array('discovery:cache', $call[1], true),
    );

    expect($cacheCall)->not->toBeNull()
        ->and($cacheCall[0])->toBe($this->tempRoot . '/vendor/bin/marko');
});

it('still returns installed status when indexer:rebuild is unavailable', function (): void {
    $runner = new class () implements CommandRunnerInterface
    {
        public function run(
            string $command,
            array $args = [],
        ): array {
            if (in_array('indexer:rebuild', $args, true)) {
                return ['exitCode' => 1, 'stdout' => '', 'stderr' => 'Unknown command: indexer:rebuild'];
            }

            return ['exitCode' => 0, 'stdout' => '', 'stderr' => ''];
        }

        public function isOnPath(
            string $binary,
        ): bool {
            return false;
        }
    };

    $orchestrator = makeInstallOrchestrator(
        makeInstallRegistry(['test-agent' => makeInstallSpyAgent(installed: true)]),
        runner: $runner,
    );

    $result = $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    $log = implode("\n", $result['log'] ?? []);
    expect($result['status'])->toBe('installed')
        ->and($log)->toContain('indexer:rebuild')
        ->and($log)->toContain('failed');
});

it('still returns installed status when a warm-up command fails', function (): void {
    $runner = new class () implements CommandRunnerInterface
    {
        public function run(
            string $command,
            array $args = [],
        ): array {
            return ['exitCode' => 1, 'stdout' => '', 'stderr' => 'something went wrong'];
        }

        public function isOnPath(
            string $binary,
        ): bool {
            return false;
        }
    };

    $orchestrator = makeInstallOrchestrator(
        makeInstallRegistry(['test-agent' => makeInstallSpyAgent(installed: true)]),
        runner: $runner,
    );

    $result = $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    expect($result['status'])->toBe('installed');
});

it('records a helpful log line when a warm-up command fails', function (): void {
    $runner = new class () implements CommandRunnerInterface
    {
        public function run(
            string $command,
            array $args = [],
        ): array {
            return ['exitCode' => 1, 'stdout' => '', 'stderr' => 'command not found: discovery'];
        }

        public function isOnPath(
            string $binary,
        ): bool {
            return false;
        }
    };

    $orchestrator = makeInstallOrchestrator(
        makeInstallRegistry(['test-agent' => makeInstallSpyAgent(installed: true)]),
        runner: $runner,
    );

    $result = $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    $log = implode("\n", $result['log'] ?? []);
    expect($log)->toContain('discovery:cache')
        ->and($log)->toContain('failed')
        ->and($log)->toContain('command not found: discovery');
});

it('records a success log line when a warm-up command succeeds', function (): void {
    $runner = makeRecordingRunner();
    $orchestrator = makeInstallOrchestrator(
        makeInstallRegistry(['test-agent' => makeInstallSpyAgent(installed: true)]),
        runner: $runner,
    );

    $result = $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    $log = implode("\n", $result['log'] ?? []);
    expect($log)->toContain('[discovery]')
        ->and($log)->toContain('[indexer]');
});

it('targets the project vendor/bin/marko for warm-up commands', function (): void {
    $runner = makeRecordingRunner();
    $orchestrator = makeInstallOrchestrator(
        makeInstallRegistry(['test-agent' => makeInstallSpyAgent(installed: true)]),
        runner: $runner,
    );

    $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    $warmUpCalls = array_filter(
        $runner->calls,
        fn ($call) => in_array($call[1][0] ?? null, ['discovery:cache', 'indexer:rebuild'], true),
    );

    expect($warmUpCalls)->not->toBeEmpty();
    foreach ($warmUpCalls as $call) {
        expect($call[0])->toBe($this->tempRoot . '/vendor/bin/marko');
    }
});

it('runs discovery:cache before indexer:rebuild', function (): void {
    mkdir($this->tempRoot . '/vendor/marko/docs-fts', 0755, true);
    mkdir($this->tempRoot . '/vendor/marko/docs', 0755, true);
    file_put_contents(
        $this->tempRoot . '/vendor/marko/docs/known-drivers.php',
        '<?php return [\'marko/docs-fts\' => \'FTS driver (recommended; fast full-text search)\'];',
    );

    $runner = makeRecordingRunner();
    $orchestrator = makeInstallOrchestrator(
        makeInstallRegistry(['test-agent' => makeInstallSpyAgent(installed: true)]),
        runner: $runner,
    );

    $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    $commandSequence = array_map(fn ($call) => $call[1][0] ?? null, $runner->calls);
    $discoveryPos = array_search('discovery:cache', $commandSequence, true);
    $indexerPos = array_search('indexer:rebuild', $commandSequence, true);
    $docsPos = array_search('docs-fts:build', $commandSequence, true);

    expect($discoveryPos)->not->toBeFalse()
        ->and($indexerPos)->not->toBeFalse()
        ->and($docsPos)->not->toBeFalse()
        ->and($discoveryPos)->toBeLessThan($indexerPos)
        ->and($indexerPos)->toBeLessThan($docsPos);
});

it('runs indexer:rebuild during install', function (): void {
    $runner = makeRecordingRunner();
    $orchestrator = makeInstallOrchestrator(
        makeInstallRegistry(['test-agent' => makeInstallSpyAgent(installed: true)]),
        runner: $runner,
    );

    $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    $rebuildCall = array_find(
        $runner->calls,
        fn ($call) => in_array('indexer:rebuild', $call[1], true),
    );

    expect($rebuildCall)->not->toBeNull()
        ->and($rebuildCall[0])->toBe($this->tempRoot . '/vendor/bin/marko');
});

it('does not hardcode the docs-fts package when resolving the driver to build', function (): void {
    mkdir($this->tempRoot . '/vendor/marko/docs-vec', 0755, true);
    mkdir($this->tempRoot . '/vendor/marko/docs', 0755, true);
    file_put_contents(
        $this->tempRoot . '/vendor/marko/docs/known-drivers.php',
        '<?php return [\'marko/docs-vec\' => \'Vector driver (recommended; semantic search)\'];',
    );

    $runner = makeRecordingRunner();
    $orchestrator = makeInstallOrchestrator(
        makeInstallRegistry(['test-agent' => makeInstallSpyAgent(installed: true)]),
        runner: $runner,
    );

    $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    $allArgs = array_merge(...array_column($runner->calls, 1));
    expect($allArgs)->not->toContain('docs-fts:build')
        ->and($allArgs)->toContain('docs-vec:build');
});

it('drops unsafe shippedSkills names from the marker and warns loudly in the log', function (): void {
    mkdir($this->tempRoot . '/.marko', 0755, true);
    file_put_contents(
        $this->tempRoot . '/.marko/devai.json',
        json_encode([
            'agents' => ['test-agent'],
            'shippedSkills' => ['.agents/skills' => ['old-skill', '../../outside', '.hidden']],
            'installedAt' => '2026-01-01T00:00:00+00:00',
        ]),
    );

    $agent = makeInstallSpyAgent(installed: true);
    $orchestrator = makeInstallOrchestrator(makeInstallRegistry(['test-agent' => $agent]));

    $result = $orchestrator->install(
        new InstallationContext(selectedAgents: ['test-agent'], force: true),
        $this->tempRoot,
    );

    $warnings = array_values(array_filter(
        $result['log'],
        static fn (string $line): bool => str_contains($line, 'shippedSkills'),
    ));

    expect($agent->installedCtx->previouslyShipped)->toBe(['.agents/skills' => ['old-skill']])
        ->and($warnings)->toHaveCount(2)
        ->and($warnings[0])->toContain('../../outside')
        ->and($warnings[1])->toContain('.hidden');
});

it('surfaces orphan-cleanup notices from the skills distributor in the install log', function (): void {
    $agent = new class () implements AgentInterface
    {
        public function name(): string
        {
            return 'test-agent';
        }

        public function displayName(): string
        {
            return 'Test Agent';
        }

        public function isInstalled(): bool
        {
            return true;
        }

        public function install(
            InstallationContext $ctx,
            string $projectRoot,
        ): void {
            SkillsDistributor::syncBundles([], $projectRoot . '/skills', ['../escape']);
        }
    };
    $orchestrator = makeInstallOrchestrator(makeInstallRegistry(['test-agent' => $agent]));

    $result = $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    $notices = array_values(array_filter(
        $result['log'],
        static fn (string $line): bool => str_contains($line, '../escape'),
    ));
    expect($notices)->toHaveCount(1);
});

it('surfaces skipped symlinked guidelines as a warning in the install log', function (): void {
    $modulePath = $this->tempRoot . '/vendor-pkg';
    mkdir($modulePath . '/resources/ai', 0755, true);
    file_put_contents($this->tempRoot . '/secret.txt', 'SECRET-MARKER-123');
    symlink($this->tempRoot . '/secret.txt', $modulePath . '/resources/ai/guidelines.md');
    $walker = devaiWalker([new ModuleInfo(name: 'acme/linked', path: $modulePath, namespace: '')]);
    $orchestrator = new InstallationOrchestrator(
        registry: makeInstallRegistry(['test-agent' => makeInstallSpyAgent(installed: true)]),
        agentsRenderer: new AgentsMdRenderer(),
        guidelinesAggregator: new GuidelinesAggregator($walker, '/dev/null'),
        skillsDistributor: new SkillsDistributor($walker, '/dev/null'),
        runner: makeRecordingRunner(),
    );

    $result = $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    $warnings = array_values(array_filter(
        $result['log'],
        static fn (string $line): bool => str_starts_with($line, '[guidelines] WARNING: '),
    ));
    expect($warnings)->toHaveCount(1)
        ->and($warnings[0])->toContain('acme/linked')
        ->toContain('symlink');
});

/**
 * @param callable(string, string): void $buildSkills receives the module's skills directory and the root
 * @return array{orchestrator: InstallationOrchestrator, distributor: SkillsDistributor}
 */
function makeSkillWarningOrchestrator(
    string $root,
    string $moduleName,
    callable $buildSkills,
): array {
    $modulePath = $root . '/' . str_replace('/', '-', $moduleName);
    mkdir($modulePath . '/resources/ai/skills', 0755, true);
    $buildSkills($modulePath . '/resources/ai/skills', $root);
    $walker = devaiWalker([new ModuleInfo(name: $moduleName, path: $modulePath, namespace: '')]);
    $distributor = new SkillsDistributor($walker, '/dev/null');

    return [
        'orchestrator' => new InstallationOrchestrator(
            registry: makeInstallRegistry(['test-agent' => makeInstallSpyAgent(installed: true)]),
            agentsRenderer: new AgentsMdRenderer(),
            guidelinesAggregator: new GuidelinesAggregator($walker, '/dev/null'),
            skillsDistributor: $distributor,
            runner: makeRecordingRunner(),
        ),
        'distributor' => $distributor,
    ];
}

/**
 * @param list<string> $log
 * @return list<string>
 */
function skillWarningLines(
    array $log,
): array {
    return array_values(array_filter(
        $log,
        static fn (string $line): bool => str_starts_with($line, '[skills] WARNING: ')
            && !str_contains($line, 'orphan'),
    ));
}

function makeSymlinkedSkill(
    string $skillsDir,
    string $root,
): void {
    mkdir($root . '/real-skill', 0755, true);
    file_put_contents($root . '/real-skill/SKILL.md', "---\nname: linked-skill\ndescription: x\n---\n");
    symlink($root . '/real-skill', $skillsDir . '/linked-skill');
}

it('logs a warning for each skipped symlinked skill', function (): void {
    ['orchestrator' => $orchestrator] = makeSkillWarningOrchestrator(
        $this->tempRoot,
        'acme/linked',
        makeSymlinkedSkill(...),
    );

    $result = $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    $warnings = skillWarningLines($result['log']);
    expect($warnings)->toHaveCount(1)
        ->and($warnings[0])->toContain('linked-skill')
        ->toContain('acme/linked')
        ->toContain('symlink');
});

it('logs skill conflict, missing SKILL.md and frontmatter warnings too', function (): void {
    ['orchestrator' => $orchestrator] = makeSkillWarningOrchestrator(
        $this->tempRoot,
        'acme/invalid',
        function (string $skillsDir): void {
            mkdir($skillsDir . '/no-skill-md', 0755, true);
            mkdir($skillsDir . '/no-frontmatter', 0755, true);
            file_put_contents($skillsDir . '/no-frontmatter/SKILL.md', "# nothing\n");
            mkdir($skillsDir . '/wrong-name', 0755, true);
            file_put_contents($skillsDir . '/wrong-name/SKILL.md', "---\nname: other\ndescription: x\n---\n");
        },
    );

    $result = $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    $text = implode("\n", skillWarningLines($result['log']));
    expect(skillWarningLines($result['log']))->toHaveCount(3)
        ->and($text)->toContain('no-skill-md')
        ->toContain('no SKILL.md')
        ->toContain('no-frontmatter')
        ->toContain('frontmatter')
        ->toContain('wrong-name')
        ->toContain('does not match');
});

it('prefixes skill warnings so they are distinguishable from guideline warnings', function (): void {
    ['orchestrator' => $orchestrator] = makeSkillWarningOrchestrator(
        $this->tempRoot,
        'acme/linked',
        makeSymlinkedSkill(...),
    );

    $result = $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    $guidelineWarnings = array_filter(
        $result['log'],
        static fn (string $line): bool => str_starts_with($line, '[guidelines] WARNING: '),
    );
    expect(skillWarningLines($result['log']))->toHaveCount(1)
        ->and($guidelineWarnings)->toBeEmpty();
});

it('logs each skill warning once per install run', function (): void {
    ['orchestrator' => $orchestrator] = makeSkillWarningOrchestrator(
        $this->tempRoot,
        'acme/linked',
        makeSymlinkedSkill(...),
    );
    $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    $second = $orchestrator->install(
        new InstallationContext(selectedAgents: ['test-agent'], force: true),
        $this->tempRoot,
    );

    expect(skillWarningLines($second['log']))->toHaveCount(1);
});

it('logs no skill warnings when no skill was skipped', function (): void {
    ['orchestrator' => $orchestrator] = makeSkillWarningOrchestrator(
        $this->tempRoot,
        'acme/valid',
        function (string $skillsDir): void {
            mkdir($skillsDir . '/good-skill', 0755, true);
            file_put_contents($skillsDir . '/good-skill/SKILL.md', "---\nname: good-skill\ndescription: x\n---\n");
        },
    );

    $result = $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    expect(skillWarningLines($result['log']))->toBeEmpty();
});

/**
 * An orchestrator with the real Codex and Gemini CLI agents, over a package that ships the
 * given skills. Every call builds a fresh package folder under $root, so a
 * later call can ship fewer skills.
 *
 * @param list<string> $skillNames
 */
function makeShippingOrchestrator(
    string $root,
    array $skillNames,
): InstallationOrchestrator {
    $modulePath = $root . '/' . uniqid('package-', true);
    foreach ($skillNames as $name) {
        mkdir($modulePath . '/resources/ai/skills/' . $name, 0755, true);
        file_put_contents(
            $modulePath . '/resources/ai/skills/' . $name . '/SKILL.md',
            "---\nname: $name\ndescription: Test\n---\n\n# $name\n",
        );
    }
    $walker = devaiWalker([new ModuleInfo(name: 'acme/web', path: $modulePath, namespace: '')]);
    $runner = devaiRunner();

    return new InstallationOrchestrator(
        registry: makeInstallRegistry(
            ['codex' => new CodexAgent($runner), 'gemini-cli' => new GeminiCliAgent($runner)],
        ),
        agentsRenderer: new AgentsMdRenderer(),
        guidelinesAggregator: new GuidelinesAggregator($walker, '/dev/null'),
        skillsDistributor: new SkillsDistributor($walker, '/dev/null'),
        runner: $runner,
    );
}

/** @return array<string, mixed> */
function readInstallMarker(
    string $root,
): array {
    return json_decode((string) file_get_contents($root . '/.marko/devai.json'), true);
}

it('records the written skills per folder in the marker', function (): void {
    $orchestrator = makeShippingOrchestrator($this->tempRoot, ['web-skill', '2024']);

    $orchestrator->install(new InstallationContext(selectedAgents: ['codex']), $this->tempRoot);

    $raw = (string) file_get_contents($this->tempRoot . '/.marko/devai.json');
    expect(readInstallMarker($this->tempRoot)['shippedSkills'])->toBe(['.agents/skills' => ['2024', 'web-skill']])
        ->and($raw)->toContain('"2024"')
        ->and(fn () => $orchestrator->install(
            new InstallationContext(selectedAgents: ['codex'], force: true),
            $this->tempRoot,
        ))->not->toThrow(Throwable::class)
        ->and(readInstallMarker($this->tempRoot)['shippedSkills'])->toBe(['.agents/skills' => ['2024', 'web-skill']]);
});

it('does not record a folder it kept', function (): void {
    mkdir($this->tempRoot . '/.agents/skills/web-skill', 0755, true);
    file_put_contents($this->tempRoot . '/.agents/skills/web-skill/SKILL.md', 'my own skill');
    $orchestrator = makeShippingOrchestrator($this->tempRoot, ['web-skill', 'other-skill']);

    $result = $orchestrator->install(new InstallationContext(selectedAgents: ['codex']), $this->tempRoot);

    expect(readInstallMarker($this->tempRoot)['shippedSkills'])->toBe(['.agents/skills' => ['other-skill']])
        ->and(file_get_contents($this->tempRoot . '/.agents/skills/web-skill/SKILL.md'))->toBe('my own skill')
        ->and(implode("\n", $result['log']))->toContain('no record of writing this folder');
});

it('reads an old marker only for the folders its agents wrote to', function (): void {
    mkdir($this->tempRoot . '/.marko', 0755, true);
    file_put_contents(
        $this->tempRoot . '/.marko/devai.json',
        json_encode([
            'agents' => ['codex', 'gemini-cli'],
            'shippedSkills' => ['old-skill', '../../outside'],
            'installedAt' => '2026-01-01T00:00:00+00:00',
        ]),
    );
    $codex = makeInstallSpyAgent(installed: true);
    $gemini = makeInstallSpyAgent(installed: true);
    $orchestrator = makeInstallOrchestrator(makeInstallRegistry(['codex' => $codex, 'gemini-cli' => $gemini]));

    $result = $orchestrator->install(
        new InstallationContext(selectedAgents: ['codex', 'gemini-cli'], force: true),
        $this->tempRoot,
    );

    $warnings = array_values(array_filter(
        $result['log'],
        static fn (string $line): bool => str_contains($line, 'shippedSkills'),
    ));
    $expected = ['.agents/skills' => ['old-skill'], '.gemini/skills' => ['old-skill']];
    expect($codex->installedCtx->previouslyShipped)->toBe($expected)
        ->and($gemini->installedCtx->previouslyShipped)->toBe($expected)
        ->and($warnings)->toHaveCount(1)
        ->and($warnings[0])->toContain('../../outside');
});

it('refreshes a stale skill copy on the first run after an upgrade', function (
    ?array $shipped,
    string $skill,
): void {
    $marker = ['agents' => ['codex'], 'installedAt' => '2026-01-01T00:00:00+00:00'];
    if ($shipped !== null) {
        $marker['shippedSkills'] = $shipped;
    }
    mkdir($this->tempRoot . '/.marko', 0755, true);
    file_put_contents($this->tempRoot . '/.marko/devai.json', json_encode($marker));
    mkdir($this->tempRoot . '/.agents/skills/' . $skill, 0755, true);
    file_put_contents($this->tempRoot . '/.agents/skills/' . $skill . '/SKILL.md', 'a stale copy');
    $orchestrator = makeShippingOrchestrator($this->tempRoot, [$skill]);

    $orchestrator->install(new InstallationContext(selectedAgents: ['codex'], force: true), $this->tempRoot);

    expect(file_get_contents($this->tempRoot . '/.agents/skills/' . $skill . '/SKILL.md'))
        ->toContain('description: Test')
        ->and(readInstallMarker($this->tempRoot)['shippedSkills'])->toBe(['.agents/skills' => [$skill]]);
})->with([
    'list without the name' => [['other-skill'], 'web-skill'],
    'empty list' => [[], 'web-skill'],
    'no shippedSkills key' => [null, 'web-skill'],
    'new marker with a refused name' => [['.agents/skills' => ['MySkill']], 'MySkill'],
]);

it('keeps the record of folders that were not synced in this run', function (): void {
    mkdir($this->tempRoot . '/.marko', 0755, true);
    file_put_contents(
        $this->tempRoot . '/.marko/devai.json',
        json_encode([
            'agents' => ['codex'],
            'shippedSkills' => ['.agents/skills' => ['web-skill']],
            'installedAt' => '2026-01-01T00:00:00+00:00',
        ]),
    );
    $orchestrator = makeShippingOrchestrator($this->tempRoot, ['web-skill']);

    $orchestrator->install(new InstallationContext(selectedAgents: ['gemini-cli'], force: true), $this->tempRoot);

    expect(readInstallMarker($this->tempRoot)['shippedSkills'])->toBe([
        '.agents/skills' => ['web-skill'],
        '.gemini/skills' => ['web-skill'],
    ]);
});

it('ignores malformed shippedSkills entries in the marker', function (
    array $marker,
): void {
    mkdir($this->tempRoot . '/.marko', 0755, true);
    file_put_contents($this->tempRoot . '/.marko/devai.json', json_encode($marker));
    $codex = makeInstallSpyAgent(installed: true);
    $orchestrator = makeInstallOrchestrator(makeInstallRegistry(['codex' => $codex]));

    $result = $orchestrator->install(new InstallationContext(selectedAgents: ['codex'], force: true), $this->tempRoot);

    $handed = $codex->installedCtx->previouslyShipped;
    expect($result['status'])->toBe('installed')
        ->and(array_keys($handed))->each->toBeString()
        ->and(array_merge(...array_values($handed) ?: [[]]))->each->toBeString()
        ->and(readInstallMarker($this->tempRoot)['shippedSkills'])->toBeArray();
})->with([
    'a number as folder value' => [['agents' => ['codex'], 'shippedSkills' => ['.agents/skills' => 5]]],
    'a nested list as a name' => [['agents' => ['codex'], 'shippedSkills' => ['.agents/skills' => [['x'], 'ok-skill']]]],
    'a string as the whole value' => [['agents' => ['codex'], 'shippedSkills' => 'old-skill']],
    'a number as folder key' => [['agents' => ['codex'], 'shippedSkills' => [5 => ['old-skill']]]],
    'an old list without agents' => [['shippedSkills' => ['old-skill']]],
    'an old list with a string as agents' => [['agents' => 'codex', 'shippedSkills' => ['old-skill']]],
    'an old list with a nested list in agents' => [['agents' => [['codex'], 'codex'], 'shippedSkills' => ['old-skill']]],
]);

it('keeps a folder the developer makes under the name of a skill devai removed earlier', function (): void {
    $codex = new InstallationContext(selectedAgents: ['codex'], force: true);
    makeShippingOrchestrator($this->tempRoot, ['web-skill'])->install($codex, $this->tempRoot);
    makeShippingOrchestrator($this->tempRoot, [])->install($codex, $this->tempRoot);
    expect(file_exists($this->tempRoot . '/.agents/skills/web-skill'))->toBeFalse();
    mkdir($this->tempRoot . '/.agents/skills/web-skill', 0755, true);
    file_put_contents($this->tempRoot . '/.agents/skills/web-skill/SKILL.md', 'my own skill');

    makeShippingOrchestrator($this->tempRoot, [])->install($codex, $this->tempRoot);

    expect(file_get_contents($this->tempRoot . '/.agents/skills/web-skill/SKILL.md'))->toBe('my own skill');
});

it('fails when only one of several names is unknown, without configuring the others', function (): void {
    $agent = makeInstallSpyAgent(installed: true);
    $runner = makeRecordingRunner();
    $orchestrator = makeInstallOrchestrator(makeInstallRegistry(['test-agent' => $agent]), runner: $runner);

    expect(fn () => $orchestrator->install(
        new InstallationContext(selectedAgents: ['test-agent', 'claud']),
        $this->tempRoot,
    ))->toThrow(DevAiInstallException::class, 'claud')
        ->and($agent->installCount)->toBe(0)
        ->and($runner->calls)->toBeEmpty()
        ->and(file_exists($this->tempRoot . '/.marko'))->toBeFalse();
});

it('installs normally over a marker with an empty agents list', function (): void {
    mkdir($this->tempRoot . '/.marko', 0755, true);
    file_put_contents($this->tempRoot . '/.marko/devai.json', json_encode(['agents' => []]));
    $agent = makeInstallSpyAgent(installed: true);
    $orchestrator = makeInstallOrchestrator(makeInstallRegistry(['test-agent' => $agent]));

    $result = $orchestrator->install(new InstallationContext(selectedAgents: ['test-agent']), $this->tempRoot);

    $marker = json_decode((string) file_get_contents($this->tempRoot . '/.marko/devai.json'), true);
    expect($result['status'])->toBe('installed')
        ->and($agent->installCount)->toBe(1)
        ->and($marker['agents'])->toBe(['test-agent']);
});

it('still skips when a valid marker exists', function (array $selectedAgents): void {
    mkdir($this->tempRoot . '/.marko', 0755, true);
    file_put_contents($this->tempRoot . '/.marko/devai.json', json_encode(['agents' => ['test-agent']]));
    $agent = makeInstallSpyAgent(installed: true);
    $orchestrator = makeInstallOrchestrator(makeInstallRegistry(['test-agent' => $agent]));
    $context = new InstallationContext(selectedAgents: $selectedAgents);

    $orchestrator->assertInstallable($context, $this->tempRoot);
    $result = $orchestrator->install($context, $this->tempRoot);

    expect($result['status'])->toBe('skipped')
        ->and($agent->installCount)->toBe(0);
})->with([
    'a valid name' => [['test-agent']],
    'no name' => [[]],
    'an unknown name' => [['claud']],
]);

it('still skips when the marker is not valid JSON or has no agents key', function (string $contents): void {
    mkdir($this->tempRoot . '/.marko', 0755, true);
    file_put_contents($this->tempRoot . '/.marko/devai.json', $contents);
    $agent = makeInstallSpyAgent(installed: true);
    $orchestrator = makeInstallOrchestrator(makeInstallRegistry(['test-agent' => $agent]));
    $context = new InstallationContext(selectedAgents: ['test-agent']);

    $orchestrator->assertInstallable($context, $this->tempRoot);
    $result = $orchestrator->install($context, $this->tempRoot);

    expect($result['status'])->toBe('skipped')
        ->and($agent->installCount)->toBe(0)
        ->and(file_get_contents($this->tempRoot . '/.marko/devai.json'))->toBe($contents);
})->with([
    'not valid JSON' => ['{not json'],
    'no agents key' => ['{"installedAt": "2026-01-01T00:00:00+00:00"}'],
]);

it('still stops at a failure that is not an unreadable config file', function (): void {
    $failing = new readonly class () implements AgentInterface
    {
        public function name(): string
        {
            return 'failing-agent';
        }

        public function displayName(): string
        {
            return 'Failing Agent';
        }

        public function isInstalled(): bool
        {
            return true;
        }

        public function install(
            InstallationContext $ctx,
            string $projectRoot,
        ): void {
            throw DevAiInstallException::alreadyRegistered($projectRoot);
        }
    };
    $next = makeInstallSpyAgent(installed: true);
    $orchestrator = makeInstallOrchestrator(
        makeInstallRegistry(['failing-agent' => $failing, 'test-agent' => $next]),
    );

    expect(fn () => $orchestrator->install(
        new InstallationContext(selectedAgents: ['failing-agent', 'test-agent']),
        $this->tempRoot,
    ))->toThrow(DevAiInstallException::class, 'already registered')
        ->and($next->installCount)->toBe(0)
        ->and(file_exists($this->tempRoot . '/.marko/devai.json'))->toBeFalse();
});
