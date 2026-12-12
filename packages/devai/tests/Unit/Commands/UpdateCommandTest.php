<?php

declare(strict_types=1);

use Marko\CodeIndexer\Module\ModuleWalker;
use Marko\CodeIndexer\ValueObject\ModuleInfo;
use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandInterface;
use Marko\Core\Command\ConfirmationPrompterInterface;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\DevAi\Commands\UpdateCommand;
use Marko\DevAi\Guidelines\GuidelinesAggregator;
use Marko\DevAi\Installation\AgentRegistry;
use Marko\DevAi\Installation\GlobalLspInstallConsent;
use Marko\DevAi\Installation\InstallationContext;
use Marko\DevAi\Installation\InstallationOrchestrator;
use Marko\DevAi\Process\CommandRunnerInterface;
use Marko\DevAi\Rendering\AgentsMdRenderer;
use Marko\DevAi\Skills\SkillsDistributor;
use Marko\Testing\Fake\FakeConfirmationPrompter;

class UpdateCommandTestStubOrchestrator extends InstallationOrchestrator
{
    public ?InstallationContext $capturedContext = null;

    public bool $installCalled = false;

    /** @var array{status: string, log?: list<string>} */
    public array $installReturn = ['status' => 'installed', 'log' => []];

    public function install(
        InstallationContext $ctx,
        string $projectRoot,
        ?callable $onProgress = null,
    ): array {
        $this->capturedContext = $ctx;
        $this->installCalled = true;

        return $this->installReturn;
    }
}

/** @noinspection PhpMissingParentConstructorInspection - Test stub intentionally skips parent */
class UpdateCommandTestNullWalker extends ModuleWalker
{
    /** @noinspection PhpMissingParentConstructorInspection */
    public function __construct() {}

    public function walk(): array
    {
        return [];
    }
}

readonly class UpdateCommandTestNullRunner implements CommandRunnerInterface
{
    /**
     * @param list<string> $onPath binaries that report as installed
     */
    public function __construct(
        private array $onPath = [],
    ) {}

    public function run(
        string $command,
        array $args = [],
    ): array {
        return ['exitCode' => 0, 'stdout' => '', 'stderr' => ''];
    }

    public function isOnPath(
        string $binary,
    ): bool {
        return in_array($binary, $this->onPath, true);
    }
}

/**
 * @param list<string> $onPath binaries that report as installed
 */
function makeUpdateTestCommand(
    UpdateCommandTestStubOrchestrator $orchestrator,
    ?GuidelinesAggregator $aggregator = null,
    ?ConfirmationPrompterInterface $prompter = null,
    array $onPath = [],
): UpdateCommand {
    return new UpdateCommand(
        $orchestrator,
        $aggregator ?? makeUpdateTestAggregator(),
        new GlobalLspInstallConsent(
            $prompter ?? new FakeConfirmationPrompter(interactive: false),
            new UpdateCommandTestNullRunner($onPath),
        ),
    );
}

function makeUpdateTestOrchestrator(): UpdateCommandTestStubOrchestrator
{
    $walker = new UpdateCommandTestNullWalker();
    $runner = new UpdateCommandTestNullRunner();

    return new UpdateCommandTestStubOrchestrator(
        registry: new AgentRegistry($runner),
        agentsRenderer: new AgentsMdRenderer(),
        guidelinesAggregator: new GuidelinesAggregator($walker, '/dev/null'),
        skillsDistributor: new SkillsDistributor($walker, '/dev/null'),
        runner: $runner,
    );
}

function makeUpdateTestAggregator(): GuidelinesAggregator
{
    return new GuidelinesAggregator(new UpdateCommandTestNullWalker(), '/dev/null');
}

/**
 * @param list<string> $flags e.g. ['--yes']
 * @return array{input: Input, output: Output, stream: resource}
 */
function makeUpdateTestInputOutput(
    array $flags = [],
): array {
    $stream = fopen('php://memory', 'rw');
    assert(is_resource($stream));

    return [
        'input' => new Input(['marko', 'devai:update', ...$flags]),
        'output' => new Output($stream),
        'stream' => $stream,
    ];
}

function readUpdateTestStream(
    mixed $stream,
): string {
    rewind($stream);

    return (string) stream_get_contents($stream);
}

beforeEach(function (): void {
    $this->tempRoot = sys_get_temp_dir() . '/devai-update-test-' . bin2hex(random_bytes(6));
    mkdir($this->tempRoot, 0755, true);
    $this->originalCwd = getcwd();
    chdir($this->tempRoot);
});

afterEach(function (): void {
    chdir($this->originalCwd);
    $iter = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($this->tempRoot, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iter as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($this->tempRoot);
});

it('is registered via Command attribute with name devai:update', function (): void {
    $reflection = new ReflectionClass(UpdateCommand::class);
    $attributes = $reflection->getAttributes(Command::class);

    expect($reflection->implementsInterface(CommandInterface::class))->toBeTrue()
        ->and($attributes)->toHaveCount(1)
        ->and($attributes[0]->newInstance()->name)->toBe('devai:update');
});

it('reads prior agent selection from .marko/devai.json', function (): void {
    mkdir($this->tempRoot . '/.marko', 0755, true);
    file_put_contents(
        $this->tempRoot . '/.marko/devai.json',
        json_encode(['agents' => ['claude-code']]),
    );

    $orchestrator = makeUpdateTestOrchestrator();
    $command = makeUpdateTestCommand($orchestrator);
    ['input' => $input, 'output' => $output] = makeUpdateTestInputOutput();
    $command->execute($input, $output);

    expect($orchestrator->capturedContext)->not->toBeNull()
        ->and($orchestrator->capturedContext->selectedAgents)->toBe(['claude-code']);
});

it('re-runs each previously selected adapter', function (): void {
    mkdir($this->tempRoot . '/.marko', 0755, true);
    file_put_contents(
        $this->tempRoot . '/.marko/devai.json',
        json_encode(['agents' => ['claude-code', 'codex']]),
    );

    $orchestrator = makeUpdateTestOrchestrator();
    $orchestrator->installReturn = ['status' => 'installed', 'log' => ['[claude-code] wrote guidelines', '[codex] wrote guidelines']];

    $command = makeUpdateTestCommand($orchestrator);
    ['input' => $input, 'output' => $output] = makeUpdateTestInputOutput();
    $result = $command->execute($input, $output);

    expect($orchestrator->installCalled)->toBeTrue()
        ->and($result)->toBe(0);
});

it('detects and reports newly contributed guidelines from new packages', function (): void {
    mkdir($this->tempRoot . '/.marko', 0755, true);
    file_put_contents(
        $this->tempRoot . '/.marko/devai.json',
        json_encode([
            'agents' => [],
            'guidelines' => ['marko/core'],
        ]),
    );

    $orchestrator = makeUpdateTestOrchestrator();

    // Build aggregator that returns marko/core + marko/authentication (the "new" one)
    $tempBase = sys_get_temp_dir() . '/devai-aggregator-' . bin2hex(random_bytes(6));
    mkdir($tempBase . '/resources/ai/guidelines', 0755, true);
    file_put_contents($tempBase . '/resources/ai/guidelines/core.md', 'core guidelines');
    $authPkgDir = $tempBase . '/packages/marko-authentication';
    mkdir($authPkgDir . '/resources/ai', 0755, true);
    file_put_contents($authPkgDir . '/resources/ai/guidelines.md', 'auth guidelines');

    /** @noinspection PhpMissingParentConstructorInspection - Test stub intentionally skips parent */
    $walker = new class ($authPkgDir) extends ModuleWalker
    {
        /** @noinspection PhpMissingParentConstructorInspection */
        public function __construct(
            private readonly string $authPath,
        ) {}

        public function walk(): array
        {
            return [new ModuleInfo(
                name: 'marko/authentication',
                path: $this->authPath,
                namespace: '',
            )];
        }
    };
    $aggregator = new GuidelinesAggregator($walker, $tempBase);

    $command = makeUpdateTestCommand($orchestrator, $aggregator);
    ['input' => $input, 'output' => $output, 'stream' => $stream] = makeUpdateTestInputOutput();
    $command->execute($input, $output);

    $captured = readUpdateTestStream($stream);
    expect($captured)->toContain('marko/authentication');

    // Cleanup tempBase
    $iter = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($tempBase, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iter as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($tempBase);
});

it('prints a summary of files changed', function (): void {
    mkdir($this->tempRoot . '/.marko', 0755, true);
    file_put_contents(
        $this->tempRoot . '/.marko/devai.json',
        json_encode(['agents' => ['claude-code']]),
    );

    $orchestrator = makeUpdateTestOrchestrator();
    $orchestrator->installReturn = ['status' => 'installed', 'log' => ['[claude-code] wrote guidelines']];

    $command = makeUpdateTestCommand($orchestrator);
    ['input' => $input, 'output' => $output, 'stream' => $stream] = makeUpdateTestInputOutput();
    $command->execute($input, $output);

    $captured = readUpdateTestStream($stream);
    expect($captured)->toContain('Update summary:')
        ->and($captured)->toContain('[claude-code] wrote guidelines');
});

function writeUpdateTestMarker(
    string $root,
): void {
    mkdir($root . '/.marko', 0755, true);
    file_put_contents($root . '/.marko/devai.json', json_encode(['agents' => ['claude-code']]));
}

it('does not run the global npm install during a non-interactive update without --yes', function (): void {
    writeUpdateTestMarker($this->tempRoot);
    $orchestrator = makeUpdateTestOrchestrator();
    $command = makeUpdateTestCommand($orchestrator, onPath: ['npm']);
    ['input' => $input, 'output' => $output, 'stream' => $stream] = makeUpdateTestInputOutput();

    $command->execute($input, $output);

    expect($orchestrator->capturedContext->skipLspDeps)->toBeTrue()
        ->and(readUpdateTestStream($stream))->toContain(
            'Skipping intelephense. Install it later with `npm install -g',
        );
});

it('skips the global npm install when the user declines during update', function (): void {
    writeUpdateTestMarker($this->tempRoot);
    $orchestrator = makeUpdateTestOrchestrator();
    $prompter = new FakeConfirmationPrompter(answers: [false]);
    $command = makeUpdateTestCommand($orchestrator, prompter: $prompter, onPath: ['npm']);
    ['input' => $input, 'output' => $output, 'stream' => $stream] = makeUpdateTestInputOutput();

    $command->execute($input, $output);

    expect($orchestrator->capturedContext->skipLspDeps)->toBeTrue()
        ->and($prompter->asked)->toHaveCount(1)
        ->and(readUpdateTestStream($stream))->toContain('Skipping intelephense.');
});

it('installs the LSP dependency during update when the user confirms or passes --yes', function (
    array $flags,
    bool $interactive,
    array $answers,
): void {
    writeUpdateTestMarker($this->tempRoot);
    $orchestrator = makeUpdateTestOrchestrator();
    $command = makeUpdateTestCommand(
        $orchestrator,
        prompter: new FakeConfirmationPrompter(answers: $answers, interactive: $interactive),
        onPath: ['npm'],
    );
    ['input' => $input, 'output' => $output] = makeUpdateTestInputOutput($flags);

    $command->execute($input, $output);

    expect($orchestrator->capturedContext->skipLspDeps)->toBeFalse();
})->with([
    'interactive confirm' => [[], true, [true]],
    '--yes non-interactive' => [['--yes'], false, []],
]);

it('skips the global npm install during update with --skip-lsp-deps without asking', function (): void {
    writeUpdateTestMarker($this->tempRoot);
    $orchestrator = makeUpdateTestOrchestrator();
    $prompter = new FakeConfirmationPrompter();
    $command = makeUpdateTestCommand($orchestrator, prompter: $prompter, onPath: ['npm']);
    ['input' => $input, 'output' => $output] = makeUpdateTestInputOutput(['--skip-lsp-deps']);

    $command->execute($input, $output);

    $prompter->assertNothingAsked();
    expect($orchestrator->capturedContext->skipLspDeps)->toBeTrue();
});

it('errors with helpful suggestion when no prior install config exists', function (): void {
    $orchestrator = makeUpdateTestOrchestrator();
    $command = makeUpdateTestCommand($orchestrator);
    ['input' => $input, 'output' => $output] = makeUpdateTestInputOutput();

    $result = $command->execute($input, $output);

    expect($result)->toBe(1);
});

function makeRealUpdateTestOrchestrator(
    string $root,
    ?string $modulePath = null,
): InstallationOrchestrator {
    $walker = devaiWalker(
        $modulePath === null
            ? []
            : [new ModuleInfo(name: 'acme/web', path: $modulePath, namespace: '')],
    );
    $runner = devaiRunner();
    $devaiRoot = $root . '/no-devai-root';

    return new InstallationOrchestrator(
        registry: new AgentRegistry($runner),
        agentsRenderer: new AgentsMdRenderer(),
        guidelinesAggregator: new GuidelinesAggregator($walker, $devaiRoot),
        skillsDistributor: new SkillsDistributor($walker, $devaiRoot),
        runner: $runner,
    );
}

function runRealUpdateTestCommand(
    string $root,
    ?string $modulePath = null,
): void {
    $command = new UpdateCommand(
        makeRealUpdateTestOrchestrator($root, $modulePath),
        new GuidelinesAggregator(devaiWalker(), $root . '/no-devai-root'),
        new GlobalLspInstallConsent(new FakeConfirmationPrompter(interactive: false), devaiRunner()),
    );
    ['input' => $input, 'output' => $output] = makeUpdateTestInputOutput();
    $command->execute($input, $output);
}

function writeUpdateTestSkill(
    string $modulePath,
    string $name,
): void {
    mkdir($modulePath . '/resources/ai/skills/' . $name, 0755, true);
    file_put_contents(
        $modulePath . '/resources/ai/skills/' . $name . '/SKILL.md',
        "---\nname: $name\ndescription: Test\n---\n\n# $name\n",
    );
}

it('removes a skill that a package added after the first install and later dropped', function (): void {
    $modulePath = $this->tempRoot . '/packages/web';
    makeRealUpdateTestOrchestrator($this->tempRoot)->install(
        new InstallationContext(selectedAgents: ['codex']),
        $this->tempRoot,
    );

    writeUpdateTestSkill($modulePath, 'web-skill');
    runRealUpdateTestCommand($this->tempRoot, $modulePath);
    expect(is_file($this->tempRoot . '/.agents/skills/web-skill/SKILL.md'))->toBeTrue();

    unlink($modulePath . '/resources/ai/skills/web-skill/SKILL.md');
    rmdir($modulePath . '/resources/ai/skills/web-skill');
    runRealUpdateTestCommand($this->tempRoot, $modulePath);

    expect(file_exists($this->tempRoot . '/.agents/skills/web-skill'))->toBeFalse();
});

it('keeps the agents, guidelines and original install date in the marker on update', function (): void {
    mkdir($this->tempRoot . '/.marko', 0755, true);
    file_put_contents(
        $this->tempRoot . '/.marko/devai.json',
        json_encode([
            'agents' => ['codex'],
            'shippedSkills' => [],
            'installedAt' => '2026-01-01T00:00:00+00:00',
            'guidelines' => ['marko/old'],
        ]),
    );

    runRealUpdateTestCommand($this->tempRoot);

    $marker = json_decode((string) file_get_contents($this->tempRoot . '/.marko/devai.json'), true);
    expect($marker['agents'])->toBe(['codex'])
        ->and($marker['installedAt'])->toBe('2026-01-01T00:00:00+00:00')
        ->and($marker['guidelines'])->toBeEmpty()
        ->and($marker)->toHaveKey('updatedAt')
        ->and($marker)->toHaveKey('shippedSkills');
});

/**
 * An UpdateCommand over a real orchestrator, with a fake command runner.
 */
function makeRealUpdateTestCommand(): UpdateCommand
{
    $runner = devaiRunner();
    $walker = new UpdateCommandTestNullWalker();

    return new UpdateCommand(
        new InstallationOrchestrator(
            registry: new AgentRegistry($runner),
            agentsRenderer: new AgentsMdRenderer(),
            guidelinesAggregator: new GuidelinesAggregator($walker, '/dev/null'),
            skillsDistributor: new SkillsDistributor($walker, '/dev/null'),
            runner: $runner,
        ),
        makeUpdateTestAggregator(),
        new GlobalLspInstallConsent(new FakeConfirmationPrompter(interactive: false), $runner),
    );
}

function writeUpdateTestCursorMarker(
    string $root,
): void {
    mkdir($root . '/.marko', 0755, true);
    file_put_contents($root . '/.marko/devai.json', json_encode([
        'agents' => ['cursor'],
        'installedAt' => '2020-01-01T00:00:00+00:00',
    ]));
    mkdir($root . '/.cursor', 0755, true);
    file_put_contents($root . '/.cursor/mcp.json', "{\n  // my servers\n}\n");
}

it('reports the failed agent and exits with 1 when its mcp.json cannot be read', function (): void {
    writeUpdateTestCursorMarker($this->tempRoot);
    ['input' => $input, 'output' => $output, 'stream' => $stream] = makeUpdateTestInputOutput(['--skip-lsp-deps']);

    $exitCode = makeRealUpdateTestCommand()->execute($input, $output);

    $printed = readUpdateTestStream($stream);
    $marker = json_decode((string) file_get_contents($this->tempRoot . '/.marko/devai.json'), true);
    expect($exitCode)->toBe(1)
        ->and($printed)->toContain('Update summary:')
        ->toContain('Error: [cursor] Cannot read .cursor/mcp.json')
        ->toContain('  Suggestion: ')
        ->and($marker['agents'])->toBe(['cursor'])
        ->and($marker['installedAt'])->toBe('2020-01-01T00:00:00+00:00');
});

it('configures the failed agent on the next update once its mcp.json is fixed', function (): void {
    writeUpdateTestCursorMarker($this->tempRoot);
    ['input' => $input, 'output' => $output] = makeUpdateTestInputOutput(['--skip-lsp-deps']);
    makeRealUpdateTestCommand()->execute($input, $output);
    file_put_contents($this->tempRoot . '/.cursor/mcp.json', '{"mcpServers":{"mine":{"command":"x"}}}');
    ['input' => $input, 'output' => $output, 'stream' => $stream] = makeUpdateTestInputOutput(['--skip-lsp-deps']);

    $exitCode = makeRealUpdateTestCommand()->execute($input, $output);

    $servers = json_decode((string) file_get_contents($this->tempRoot . '/.cursor/mcp.json'))->mcpServers;
    expect($exitCode)->toBe(0)
        ->and(readUpdateTestStream($stream))->toContain('[cursor] configured')
        ->and($servers->mine->command)->toBe('x')
        ->and($servers->{'marko-mcp'}->type)->toBe('stdio');
});

function writeUpdateTestMcpJson(
    string $root,
    string $agent,
    string $relativePath,
    string $contents,
): void {
    mkdir($root . '/.marko', 0755, true);
    file_put_contents($root . '/.marko/devai.json', json_encode([
        'agents' => [$agent],
        'installedAt' => '2020-01-01T00:00:00+00:00',
    ]));
    mkdir(dirname($root . '/' . $relativePath), 0755, true);
    file_put_contents($root . '/' . $relativePath, $contents);
}

it('accepts an mcp.json with comments that already has the marko server', function (
    string $agent,
    string $relativePath,
    string $serversKey,
): void {
    $contents = "{\n  // my servers\n  \"$serversKey\": {\n    \"marko-mcp\": {\"command\": \"x\"}\n  }\n}\n";
    writeUpdateTestMcpJson($this->tempRoot, $agent, $relativePath, $contents);
    ['input' => $input, 'output' => $output, 'stream' => $stream] = makeUpdateTestInputOutput(['--skip-lsp-deps']);

    $exitCode = makeRealUpdateTestCommand()->execute($input, $output);

    $printed = readUpdateTestStream($stream);
    expect($exitCode)->toBe(0)
        ->and(file_get_contents($this->tempRoot . '/' . $relativePath))->toBe($contents)
        ->and($printed)->toContain($relativePath . ' is not valid JSON')
        ->toContain('already has marko-mcp')
        ->not->toContain('Error:');
})->with([
    'cursor' => ['cursor', '.cursor/mcp.json', 'mcpServers'],
    'copilot' => ['copilot', '.vscode/mcp.json', 'servers'],
]);

it('still fails when the marko server is only mentioned in a comment', function (string $contents): void {
    writeUpdateTestMcpJson($this->tempRoot, 'cursor', '.cursor/mcp.json', $contents);
    ['input' => $input, 'output' => $output, 'stream' => $stream] = makeUpdateTestInputOutput(['--skip-lsp-deps']);

    $exitCode = makeRealUpdateTestCommand()->execute($input, $output);

    expect($exitCode)->toBe(1)
        ->and(file_get_contents($this->tempRoot . '/.cursor/mcp.json'))->toBe($contents)
        ->and(readUpdateTestStream($stream))->toContain('Error: [cursor] Cannot read .cursor/mcp.json');
})->with([
    'line comment' => ["{\n  // \"marko-mcp\": {}\n  \"mcpServers\": {}\n}\n"],
    'block comment' => ["{\n  /* \"marko-mcp\": {} */\n  \"mcpServers\": {}\n}\n"],
    'string value' => ["{\n  // my servers\n  \"note\": \"marko-mcp\"\n}\n"],
]);

it('finds the marko server after a string that holds two slashes', function (): void {
    $contents = "{\n  // my servers\n  \"mcpServers\": {\"docs\": {\"url\": \"https://x\"}, "
        . "\"marko-mcp\": {\"command\": \"x\"}}\n}\n";
    writeUpdateTestMcpJson($this->tempRoot, 'cursor', '.cursor/mcp.json', $contents);
    ['input' => $input, 'output' => $output] = makeUpdateTestInputOutput(['--skip-lsp-deps']);

    $exitCode = makeRealUpdateTestCommand()->execute($input, $output);

    expect($exitCode)->toBe(0)
        ->and(file_get_contents($this->tempRoot . '/.cursor/mcp.json'))->toBe($contents);
});

it('still fails when a valid mcp.json that is not an object holds the marko server', function (): void {
    $contents = '[{"marko-mcp": {}}]';
    writeUpdateTestMcpJson($this->tempRoot, 'cursor', '.cursor/mcp.json', $contents);
    ['input' => $input, 'output' => $output, 'stream' => $stream] = makeUpdateTestInputOutput(['--skip-lsp-deps']);

    $exitCode = makeRealUpdateTestCommand()->execute($input, $output);

    expect($exitCode)->toBe(1)
        ->and(file_get_contents($this->tempRoot . '/.cursor/mcp.json'))->toBe($contents)
        ->and(readUpdateTestStream($stream))->toContain('Error: [cursor] Cannot read .cursor/mcp.json');
});
