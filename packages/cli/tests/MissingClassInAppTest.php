<?php

declare(strict_types=1);

use Marko\Cli\CliKernel;
use Marko\Cli\ProjectFinder;
use Marko\Core\Command\Output;

require_once dirname(__DIR__, 3) . '/tests/Support/app-project.php';

it(
    'prints the missing class and the fix when any command runs in the broken app',
    function (string $command): void {
        $id = bin2hex(random_bytes(6));
        $namespace = "BrokenReports$id";
        $project = createIntegrationProject(['core', 'cli', 'clock', 'config', 'routing']);
        $module = "$project/app/reports";

        mkdir("$module/src", 0755, true);
        file_put_contents("$module/composer.json", json_encode([
            'name' => 'app/reports',
            'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ]));
        file_put_contents(
            "$module/src/ReportSummary.php",
            "<?php\n\nnamespace $namespace;\n\nuse Marko\\Nope\\Attributes\\Gone;\n\n#[Gone]\nclass ReportSummary {}\n",
        );

        $finder = new class ($project) extends ProjectFinder
        {
            public function __construct(
                private readonly string $project,
            ) {}

            public function find(
                ?string $startPath = null,
            ): string {
                return $this->project;
            }
        };
        $stream = fopen('php://memory', 'w+');
        $previousEnv = $_ENV['APP_ENV'] ?? null;
        $_ENV['APP_ENV'] = 'production';

        try {
            $exitCode = new CliKernel($finder, output: new Output($stream))->run(['marko', $command]);
            // A failed boot leaves the bootstrap error handler installed.
            restore_exception_handler();
            restore_error_handler();

            rewind($stream);
            $printed = stream_get_contents($stream);

            expect($exitCode)->toBe(1)
                ->and($printed)->toContain(
                    "Error: Attribute class 'Marko\\Nope\\Attributes\\Gone' on class $namespace\\ReportSummary does not exist",
                )
                ->and($printed)->toContain('Context: While loading ' . realpath($module) . '/src/ReportSummary.php')
                ->and($printed)->toContain('Suggestion: Install the package with: composer require marko/nope');
        } finally {
            if ($previousEnv === null) {
                unset($_ENV['APP_ENV']);
            } else {
                $_ENV['APP_ENV'] = $previousEnv;
            }

            removeIntegrationProject($project);
        }
    },
)->with([
    'list' => ['list'],
    'discovery:cache' => ['discovery:cache'],
]);
