<?php

declare(strict_types=1);

namespace Marko\Roadrunner\Tests\Command;

use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandInterface;
use Marko\Core\Command\Input;
use Marko\Core\Path\ProjectPaths;
use Marko\Roadrunner\Command\ServeCommand;
use Marko\Roadrunner\Exceptions\RoadRunnerException;
use Marko\Testing\Fake\FakeConfigRepository;
use ReflectionClass;

describe('ServeCommand', function (): void {
    it('registers an rr serve command', function (): void {
        $reflection = new ReflectionClass(ServeCommand::class);
        $attributes = $reflection->getAttributes(Command::class);

        expect($attributes)->toHaveCount(1)
            ->and($attributes[0]->newInstance()->name)->toBe('rr:serve')
            ->and($reflection->implementsInterface(CommandInterface::class))->toBeTrue();
    });

    it('fails with installation guidance when the roadrunner binary is missing', function (): void {
        $tempDir = Helpers::tempProjectDir();
        $command = Helpers::serveCommand(
            binaryLocator: new FakeBinaryLocator(null),
            paths: new ProjectPaths($tempDir),
        );

        expect(fn () => $command->execute(new Input(['marko', 'rr:serve']), Helpers::output()))
            ->toThrow(RoadRunnerException::class, 'RoadRunner binary not found.');

        $exception = RoadRunnerException::binaryNotFound();

        expect($exception->getSuggestion())->toContain('roadrunner.dev');

        Helpers::removeTempProjectDir($tempDir);
    });

    it('passes a custom config path through to roadrunner when given one', function (): void {
        $tempDir = Helpers::tempProjectDir();
        $processRunner = new FakeProcessRunner();
        $command = Helpers::serveCommand(
            processRunner: $processRunner,
            paths: new ProjectPaths($tempDir),
        );

        $command->execute(new Input(['marko', 'rr:serve', '--config=custom.rr.yaml']), Helpers::output());

        expect($processRunner->lastCommand)->toContain('custom.rr.yaml')
            ->and(file_exists($tempDir . '/custom.rr.yaml'))->toBeTrue()
            ->and(file_exists($tempDir . '/.rr.yaml'))->toBeFalse();

        Helpers::removeTempProjectDir($tempDir);
    });

    it('uses a UNC config path as given instead of prefixing the project root', function (): void {
        // On a non-Windows host the UNC path is a plain relative filename, so
        // using it as given lands in the cwd rather than under the project root.
        $workDir = Helpers::tempProjectDir();
        $projectDir = Helpers::tempProjectDir();
        $uncPath = '\\\\server\\share\\rr.yaml';
        $processRunner = new FakeProcessRunner();
        $command = Helpers::serveCommand(
            processRunner: $processRunner,
            paths: new ProjectPaths($projectDir),
        );
        $originalCwd = getcwd();
        chdir($workDir);

        try {
            $command->execute(new Input(['marko', 'rr:serve', '--config=' . $uncPath]), Helpers::output());
        } finally {
            chdir($originalCwd);
        }

        expect($processRunner->lastCommand)->toEndWith(' serve -c ' . escapeshellarg($uncPath))
            ->and(file_exists($workDir . '/' . $uncPath))->toBeTrue();

        Helpers::removeTempProjectDir($workDir);
        Helpers::removeTempProjectDir($projectDir);
    });

    it('refuses to overwrite an existing rr yaml', function (): void {
        $tempDir = Helpers::tempProjectDir();
        $existingContents = "# hand-tuned config, do not touch\n";
        file_put_contents($tempDir . '/.rr.yaml', $existingContents);
        ['stream' => $stream, 'output' => $output] = Helpers::outputStream();
        $command = Helpers::serveCommand(paths: new ProjectPaths($tempDir));

        $command->execute(new Input(['marko', 'rr:serve']), $output);
        rewind($stream);

        expect(file_get_contents($tempDir . '/.rr.yaml'))->toBe($existingContents)
            ->and(stream_get_contents($stream))->toContain("Using existing config: $tempDir/.rr.yaml");

        Helpers::removeTempProjectDir($tempDir);
    });

    it('renders the configured maximum request size', function (): void {
        $tempDir = Helpers::tempProjectDir();
        $command = Helpers::serveCommand(
            paths: new ProjectPaths($tempDir),
            configRepository: new FakeConfigRepository(['roadrunner.max_request_size' => 32]),
        );

        $command->execute(new Input(['marko', 'rr:serve']), Helpers::output());

        expect(file_get_contents($tempDir . '/.rr.yaml'))->toContain('max_request_size: 32');

        Helpers::removeTempProjectDir($tempDir);
    });
});
