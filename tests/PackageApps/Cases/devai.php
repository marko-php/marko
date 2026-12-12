<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\DevAi\Writing\GuidelinesWriter;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    with: ['docs-fts'],
    files: [
        ...packageAppModule('PackageApps\\Devai\\', <<<'PHP'
            <?php

            declare(strict_types=1);

            use Marko\DevAi\Process\CommandRunnerInterface;
            use PackageApps\Devai\RecordingRunner;

            // devai:install starts other programs (marko itself, npm, the agents' tools), so none of them may run
            return [
                'bindings' => [
                    CommandRunnerInterface::class => RecordingRunner::class,
                ],
            ];
            PHP),
        'app/package-app/src/RecordingRunner.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Devai;

            use Marko\DevAi\Process\CommandRunnerInterface;

            class RecordingRunner implements CommandRunnerInterface
            {
                public function run(
                    string $command,
                    array $args = [],
                ): array {
                    file_put_contents(
                        getcwd() . '/storage/runner.log',
                        'run ' . implode(' ', [$command, ...$args]) . "\n",
                        FILE_APPEND,
                    );

                    return ['exitCode' => 0, 'stdout' => '', 'stderr' => ''];
                }

                public function isOnPath(
                    string $binary,
                ): bool {
                    return false;
                }
            }
            PHP,
        'app/package-app/resources/ai/guidelines.md' => <<<'MD'
            # Package app

            Prefer constructor injection in the package app.
            MD,
    ],
    use: function (Application $app): void {
        // An agent may write to the home directory, so HOME points to an empty folder of the project.
        // The harness puts the environment back after the case.
        $project = getcwd();
        $home = "$project/home";
        mkdir($home);

        foreach (['HOME', 'USERPROFILE'] as $variable) {
            $_ENV[$variable] = $home;
            $_SERVER[$variable] = $home;
            putenv("$variable=$home");
        }

        $result = runIntegrationCommand($app, 'devai:install', [
            '--agents=cursor',
            '--skip-lsp-deps',
            '--no-interaction',
        ]);

        $agentsMd = (string) file_get_contents("$project/AGENTS.md");
        $rule = (string) file_get_contents("$project/.cursor/rules/marko.mdc");
        $mcp = json_decode((string) file_get_contents("$project/.cursor/mcp.json"), true, flags: JSON_THROW_ON_ERROR);
        $marker = json_decode(
            (string) file_get_contents("$project/.marko/devai.json"),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $commands = file("$project/storage/runner.log", FILE_IGNORE_NEW_LINES);

        expect($result['exitCode'])->toBe(0)
            ->and($result['output'])->toContain('[cursor] configured')
            ->and($agentsMd)
            ->toContain(GuidelinesWriter::MARKER_BEGIN)
            ->toContain(GuidelinesWriter::MARKER_END)
            ->toContain('Prefer constructor injection in the package app')
            ->and($rule)
            ->toContain('alwaysApply: true')
            ->toContain('Prefer constructor injection in the package app')
            ->and($mcp['mcpServers']['marko-mcp']['args'])->toBe(['mcp:serve'])
            ->and($mcp['mcpServers']['marko-mcp']['command'])->toEndWith('/vendor/bin/marko')
            ->and($marker['agents'])->toBe(['cursor'])
            // The recording runner stood in for every program devai:install would have started
            ->and(array_map(fn (string $line): string => substr($line, strlen('run ')), $commands))
            ->toContain(
                $mcp['mcpServers']['marko-mcp']['command'] . ' discovery:cache',
                $mcp['mcpServers']['marko-mcp']['command'] . ' indexer:rebuild',
                $mcp['mcpServers']['marko-mcp']['command'] . ' docs-fts:build',
            )
            ->and(array_diff((array) scandir($home), ['.', '..']))->toBeEmpty();
    },
);
