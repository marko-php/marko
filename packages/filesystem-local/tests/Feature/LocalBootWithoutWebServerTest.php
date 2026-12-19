<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Filesystem\Contracts\FilesystemManagerInterface;

use function Marko\Filesystem\Local\Tests\Support\isolateDiscoveryEnvironment;
use function Marko\Filesystem\Local\Tests\Support\restoreDiscoveryEnvironment;

require_once __DIR__ . '/../Support/ProjectHelpers.php';
require_once dirname(__DIR__, 4) . '/tests/Support/app-project.php';

it(
    'boots an app without a web server and without APP_URL and URL_SIGNING_KEY',
    function (?string $value): void {
        $project = createIntegrationProject(['core', 'clock', 'config', 'filesystem', 'routing', 'filesystem-local']);
        $saved = isolateDiscoveryEnvironment();
        $variables = ['APP_URL', 'URL_SIGNING_KEY'];

        foreach ($variables as $name) {
            unset($_ENV[$name]);
            putenv($name);

            if ($value !== null) {
                $_ENV[$name] = $value;
                putenv("$name=$value");
            }
        }

        try {
            $app = Application::boot($project);
            $command = runIntegrationCommand($app, 'routing:signing-key');
            $app->container->get(FilesystemManagerInterface::class)->disk('local')->write('note.txt', 'hello');

            expect($command['exitCode'])->toBe(0)
                ->and(trim($command['output']))->toMatch('/^[0-9a-f]{64}$/')
                ->and(file_get_contents($project . '/storage/note.txt'))->toBe('hello');
        } finally {
            foreach ($variables as $name) {
                unset($_ENV[$name]);
                putenv($name);
            }

            restoreDiscoveryEnvironment($saved);
            removeIntegrationProject($project);
        }
    },
)->with([
    'unset' => [null],
    'empty' => [''],
]);
