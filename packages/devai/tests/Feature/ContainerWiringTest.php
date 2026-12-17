<?php

declare(strict_types=1);

use Marko\Cli\CliKernel;
use Marko\Cli\ProjectFinder;
use Marko\Config\ConfigRepository;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandDefinition;
use Marko\Core\Command\CommandRegistry;
use Marko\Core\Command\CommandRunner as ConsoleCommandRunner;
use Marko\Core\Command\ConfirmationPrompterInterface;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Core\Command\StdinConfirmationPrompter;
use Marko\Core\Container\BindingRegistry;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Module\ManifestParser;
use Marko\Core\Path\ProjectPaths;
use Marko\DevAi\Commands\InstallCommand;
use Marko\DevAi\Commands\UpdateCommand;
use Marko\DevAi\Installation\InstallationContext;
use Marko\DevAi\Installation\InstallationOrchestrator;
use Marko\DevAi\Process\CommandRunner;
use Marko\DevAi\Process\CommandRunnerInterface;
use Marko\DevAi\Skills\SkillsDistributor;
use Marko\DevAi\Writing\GuidelinesWriter;

function bootDevAiContainer(
    ?string $projectRoot = null,
    ?CommandRunnerInterface $runner = null,
): Container {
    $container = new Container();
    $container->instance(ContainerInterface::class, $container);
    $container->instance(ProjectPaths::class, new ProjectPaths($projectRoot ?? sys_get_temp_dir()));
    // What Application binds and CommandRunner registers for a running command
    $container->bind(ConfirmationPrompterInterface::class, StdinConfirmationPrompter::class);
    $container->instance(Input::class, new Input(['marko', 'devai:install']));
    $container->instance(Output::class, new Output(fopen('php://memory', 'w')));
    // What marko/config binds in a running app, loaded with devai's shipped defaults
    $container->instance(
        ConfigRepositoryInterface::class,
        new ConfigRepository(['devai' => require dirname(__DIR__, 2) . '/config/devai.php']),
    );

    $parser = new ManifestParser();
    $registry = new BindingRegistry($container);

    $registry->registerModule($parser->parse(dirname(__DIR__, 3) . '/codeindexer'));
    $registry->registerModule($parser->parse(dirname(__DIR__, 3) . '/process'));
    $registry->registerModule($parser->parse(dirname(__DIR__, 2)));

    if ($runner !== null) {
        // module.php binds the real runner
        $container->instance(CommandRunnerInterface::class, $runner);
    }

    return $container;
}

it('resolves InstallCommand through the container', function (): void {
    $container = bootDevAiContainer();

    expect($container->get(InstallCommand::class))
        ->toBeInstanceOf(InstallCommand::class);
});

it('resolves UpdateCommand through the container', function (): void {
    $container = bootDevAiContainer();

    expect($container->get(UpdateCommand::class))
        ->toBeInstanceOf(UpdateCommand::class);
});

it('binds CommandRunnerInterface to CommandRunner', function (): void {
    $container = bootDevAiContainer();

    expect($container->get(CommandRunnerInterface::class))
        ->toBeInstanceOf(CommandRunner::class);
});

/**
 * A project with one module that ships one skill.
 */
function devaiProjectWithModuleSkill(): string
{
    $root = devaiTempDir();
    mkdir($root . '/app/web/resources/ai/skills/web-skill', 0755, true);
    file_put_contents(
        $root . '/app/web/composer.json',
        json_encode(['name' => 'acme/web', 'extra' => ['marko' => ['module' => true]]]),
    );
    file_put_contents(
        $root . '/app/web/resources/ai/skills/web-skill/SKILL.md',
        "---\nname: web-skill\ndescription: A skill of the web module\n---\n# Web\n",
    );

    return $root;
}

it('installs a module\'s skill for every skill-capable agent', function (array $agents, array $folders): void {
    $root = devaiProjectWithModuleSkill();

    try {
        SkillsDistributor::takeNotices();
        $container = bootDevAiContainer($root, devaiRunner());
        $orchestrator = $container->get(InstallationOrchestrator::class);

        $result = $orchestrator->install(new InstallationContext(selectedAgents: $agents, skipLspDeps: true), $root);

        foreach ($folders as $folder) {
            expect(is_file("$root/$folder/web-skill/SKILL.md"))->toBeTrue("$folder has web-skill")
                ->and(is_file("$root/$folder/create-module/SKILL.md"))->toBe($folder !== '.claude/skills');
        }
        expect(is_dir($root . '/.cursor/skills'))->toBeFalse()
            ->and(implode("\n", $result['log'] ?? []))->not->toContain('web-skill');
    } finally {
        devaiRemoveDir($root);
    }
})->with([
    'claude-code' => [['claude-code'], ['.claude/skills']],
    'codex' => [['codex'], ['.agents/skills']],
    'cursor' => [['cursor'], ['.agents/skills']],
    'copilot' => [['copilot'], ['.github/skills']],
    'gemini-cli' => [['gemini-cli'], ['.gemini/skills']],
    'junie' => [['junie'], ['.junie/skills']],
    'all six' => [
        ['claude-code', 'codex', 'cursor', 'copilot', 'gemini-cli', 'junie'],
        ['.claude/skills', '.agents/skills', '.github/skills', '.gemini/skills', '.junie/skills'],
    ],
]);

it('installs Junie through InstallationOrchestrator into .junie', function (): void {
    $root = devaiProjectWithModuleSkill();

    try {
        SkillsDistributor::takeNotices();
        $container = bootDevAiContainer($root, devaiRunner());

        $container->get(InstallationOrchestrator::class)->install(
            new InstallationContext(selectedAgents: ['junie'], skipLspDeps: true),
            $root,
        );

        expect(is_file($root . '/.junie/guidelines.md'))->toBeTrue()
            ->and(is_file($root . '/.junie/skills/web-skill/SKILL.md'))->toBeTrue()
            ->and(is_file($root . '/AGENTS.md'))->toBeTrue()
            ->and(is_dir($root . '/junie'))->toBeFalse();
    } finally {
        devaiRemoveDir($root);
    }
});

it('keeps a developer\'s own .junie/skills folder when upgrading from junie/', function (): void {
    $root = devaiProjectWithModuleSkill();

    try {
        foreach (['web-skill', 'old-skill'] as $name) {
            mkdir("$root/.junie/skills/$name", 0755, true);
            file_put_contents("$root/.junie/skills/$name/SKILL.md", "# Mine $name");
        }
        mkdir($root . '/junie', 0755, true);
        file_put_contents(
            $root . '/junie/guidelines.md',
            GuidelinesWriter::MARKER_BEGIN . "\nOld\n" . GuidelinesWriter::MARKER_END . "\n",
        );
        mkdir($root . '/.marko', 0755, true);
        file_put_contents($root . '/.marko/devai.json', json_encode([
            'agents' => ['junie'],
            'shippedSkills' => ['web-skill', 'old-skill'],
        ]));
        SkillsDistributor::takeNotices();
        $container = bootDevAiContainer($root, devaiRunner());

        $result = $container->get(InstallationOrchestrator::class)->install(
            new InstallationContext(selectedAgents: ['junie'], force: true, skipLspDeps: true),
            $root,
        );

        expect(file_get_contents($root . '/.junie/skills/web-skill/SKILL.md'))->toBe('# Mine web-skill')
            ->and(file_get_contents($root . '/.junie/skills/old-skill/SKILL.md'))->toBe('# Mine old-skill')
            ->and(implode("\n", $result['log'] ?? []))->toContain('[junie] WARNING:');
    } finally {
        devaiRemoveDir($root);
    }
});

it(
    'keeps folders a developer made under a shipped name on the first run after an upgrade',
    function (string $agent, string $folder, array $markerAgents): void {
        $root = devaiProjectWithModuleSkill();

        try {
            foreach (['web-skill', 'old-skill'] as $name) {
                mkdir("$root/$folder/$name", 0755, true);
                file_put_contents("$root/$folder/$name/SKILL.md", "# Mine $name");
            }
            mkdir($root . '/.marko', 0755, true);
            file_put_contents($root . '/.marko/devai.json', json_encode([
                'agents' => $markerAgents,
                'shippedSkills' => ['web-skill', 'old-skill', 'create-module'],
            ]));
            SkillsDistributor::takeNotices();
            $container = bootDevAiContainer($root, devaiRunner());

            $result = $container->get(InstallationOrchestrator::class)->install(
                new InstallationContext(selectedAgents: [$agent], force: true, skipLspDeps: true),
                $root,
            );

            expect(file_get_contents("$root/$folder/web-skill/SKILL.md"))->toBe('# Mine web-skill')
                ->and(file_get_contents("$root/$folder/old-skill/SKILL.md"))->toBe('# Mine old-skill')
                ->and(implode("\n", $result['log'] ?? []))->toContain("Did not write skill 'web-skill'");
        } finally {
            devaiRemoveDir($root);
        }
    },
)->with([
    'claude-code' => ['claude-code', '.claude/skills', ['codex', 'claude-code']],
    'cursor' => ['cursor', '.agents/skills', ['cursor']],
    'copilot' => ['copilot', '.github/skills', ['codex', 'copilot']],
]);

class DevAiFixedProjectFinder extends ProjectFinder
{
    public function __construct(
        private readonly string $root,
    ) {}

    public function find(
        ?string $startPath = null,
    ): string {
        return $this->root;
    }
}

/**
 * Run `marko devai:install` through the real CliKernel and command runner, in a
 * temporary project, with a runner that finds no agent CLI on PATH.
 *
 * @param list<string> $arguments
 * @return array{exitCode: int, output: string}
 */
function runDevAiInstallThroughConsole(
    string $root,
    array $arguments,
): array {
    mkdir($root . '/vendor', 0755, true);
    file_put_contents($root . '/vendor/autoload.php', "<?php\n");

    $container = bootDevAiContainer($root, devaiRunner());
    $attribute = new ReflectionClass(InstallCommand::class)->getAttributes(Command::class)[0]->newInstance();
    $registry = new CommandRegistry();
    $registry->register(new CommandDefinition(
        commandClass: InstallCommand::class,
        name: $attribute->name,
        flags: $attribute->flags,
        destructive: $attribute->destructive,
        options: $attribute->options,
    ));
    $stream = fopen('php://memory', 'r+');
    $kernel = new CliKernel(
        new DevAiFixedProjectFinder($root),
        static fn (): object => new readonly class (new ConsoleCommandRunner($container, $registry))
        {
            public function __construct(
                public ConsoleCommandRunner $commandRunner,
            ) {}

            public function initialize(
                bool $useDiscoveryCache = true,
            ): void {}
        },
        new Output($stream),
    );

    $previousDirectory = getcwd();
    chdir($root);

    try {
        $exitCode = $kernel->run(['marko', 'devai:install', ...$arguments]);
    } finally {
        chdir($previousDirectory);
    }

    rewind($stream);

    return ['exitCode' => $exitCode, 'output' => (string) stream_get_contents($stream)];
}

it('returns a non-zero exit code through the real console', function (array $arguments, string $errorText): void {
    $root = devaiTempDir();

    try {
        $result = runDevAiInstallThroughConsole($root, $arguments);
        $errorLine = array_find(
            explode("\n", $result['output']),
            static fn (string $line): bool => str_starts_with($line, 'Error:'),
        );

        expect($result['exitCode'])->toBe(1)
            ->and(is_file($root . '/.marko/devai.json'))->toBeFalse()
            ->and($result['output'])->toContain('--agents=')
            ->toContain('claude-code')
            ->and($errorLine)->toContain($errorText);
    } finally {
        devaiRemoveDir($root);
    }
})->with([
    'no agent found' => [[], 'No AI agents to configure.'],
    'misspelled agent' => [['--agents=claud'], 'claud'],
]);

it('does not change a config file it cannot read', function (string $agent, string $file, string $content): void {
    $root = devaiProjectWithModuleSkill();

    try {
        mkdir(dirname("$root/$file"), 0755, true);
        file_put_contents("$root/$file", $content);
        SkillsDistributor::takeNotices();
        $runner = devaiRunner();
        $container = bootDevAiContainer($root, $runner);

        $container->get(InstallationOrchestrator::class)->install(
            new InstallationContext(selectedAgents: [$agent], skipLspDeps: true),
            $root,
        );

        expect(file_get_contents("$root/$file"))->toBe($content)
            ->and(array_column($runner->calls, 'command'))->not->toContain('claude');
    } finally {
        devaiRemoveDir($root);
    }
})->with(function (): Generator {
    $files = [
        'cursor' => '.cursor/mcp.json',
        'copilot' => '.vscode/mcp.json',
        'claude-code' => '.claude/settings.json',
    ];
    $contents = [
        'with comments' => "{\n  // my servers\n  \"mcpServers\": {\"mine\": {\"command\": \"x\"}}\n}\n",
        'with a trailing comma' => "{\n  \"servers\": {\"mine\": {\"command\": \"x\"},},\n}\n",
        'with a JSON list' => "[\"mine\"]\n",
    ];

    foreach ($files as $agent => $file) {
        foreach ($contents as $label => $content) {
            yield "$agent $label" => [$agent, $file, $content];
        }
    }
});

it('installs the other agents when one mcp.json cannot be read', function (): void {
    $root = devaiProjectWithModuleSkill();

    try {
        $unreadable = "{\n  // my servers\n  \"mcpServers\": {}\n}\n";
        mkdir($root . '/.cursor', 0755, true);
        file_put_contents($root . '/.cursor/mcp.json', $unreadable);
        SkillsDistributor::takeNotices();
        $runner = devaiRunner();
        $container = bootDevAiContainer($root, $runner);
        $agents = ['cursor', 'copilot', 'gemini-cli'];

        $result = $container->get(InstallationOrchestrator::class)->install(
            new InstallationContext(selectedAgents: $agents, skipLspDeps: true),
            $root,
        );

        $log = implode("\n", $result['log'] ?? []);
        $marker = json_decode((string) file_get_contents($root . '/.marko/devai.json'), true);

        expect(file_get_contents($root . '/.cursor/mcp.json'))->toBe($unreadable)
            ->and(is_file($root . '/.vscode/mcp.json'))->toBeTrue()
            ->and(array_column($runner->calls, 'command'))->toContain('gemini')
            ->and($result['status'])->toBe('installed')
            ->and(array_keys($result['failures'] ?? []))->toBe(['cursor'])
            ->and($log)->toContain('[cursor] FAILED:')
            ->not->toContain('[cursor] configured')
            ->toContain('[copilot] configured')
            ->toContain('[gemini-cli] configured')
            ->and($marker['agents'])->toBe($agents);
    } finally {
        devaiRemoveDir($root);
    }
});
