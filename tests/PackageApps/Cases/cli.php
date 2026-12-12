<?php

declare(strict_types=1);

use Marko\Cli\CliKernel;
use Marko\Cli\ProjectFinder;
use Marko\Core\Application;
use Marko\Core\Command\Output;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    files: [
        ...packageAppModule('PackageApps\\Cli\\'),
        'app/package-app/src/GreetCommand.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Cli;

            use Marko\Core\Attributes\Command;
            use Marko\Core\Command\CommandInterface;
            use Marko\Core\Command\Input;
            use Marko\Core\Command\Output;

            #[Command(name: 'greet:send', description: 'Say hello', flags: ['loud'], options: ['greeting'])]
            class GreetCommand implements CommandInterface
            {
                public function execute(
                    Input $input,
                    Output $output,
                ): int {
                    $greeting = $input->getOption('greeting') ?? 'Hello';
                    $line = "$greeting, {$input->getArgument(0)}!";
                    $output->writeLine($input->hasOption('loud') ? strtoupper($line) : $line);

                    return 0;
                }
            }
            PHP,
    ],
    use: function (Application $booted): void {
        $run = function (array $argv): array {
            $stream = fopen('php://memory', 'w+');
            $apps = [];
            $kernel = new CliKernel(
                new ProjectFinder(),
                function (string $projectRoot) use (&$apps): Application {
                    return $apps[] = new Application(
                        vendorPath: $projectRoot . '/vendor',
                        modulesPath: $projectRoot . '/modules',
                        appPath: $projectRoot . '/app',
                    );
                },
                new Output($stream),
            );

            try {
                $exitCode = $kernel->run($argv);
            } finally {
                array_walk($apps, function (Application $app): void {
                    $app->shutdown();
                });
            }

            rewind($stream);

            return ['exitCode' => $exitCode, 'output' => (string) stream_get_contents($stream)];
        };

        $greeted = $run(['marko', 'greet:send', 'Mark', '--greeting=Howdy', '--loud']);
        $quiet = $run(['marko', 'greet:send', 'Mark']);
        $typo = $run(['marko', 'greet:send', 'Mark', '--loudd']);
        $list = $run(['marko', 'list']);

        expect($greeted)->toBe(['exitCode' => 0, 'output' => "HOWDY, MARK!\n"])
            ->and($quiet)->toBe(['exitCode' => 0, 'output' => "Hello, Mark!\n"])
            ->and($typo['exitCode'])->toBe(1)
            ->and($typo['output'])->toContain("does not accept the option '--loudd'")
            ->and($list['output'])->toContain('greet:send');
    },
);
