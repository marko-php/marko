<?php

declare(strict_types=1);

namespace Marko\Testing\Console;

use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Application;
use Marko\Core\Command\ErrorOutput;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Core\Container\Container;
use Marko\Core\Exceptions\ArgumentConflictException;
use Marko\Core\Exceptions\ArgumentException;
use Marko\Core\Exceptions\BindingConflictException;
use Marko\Core\Exceptions\BindingException;
use Marko\Core\Exceptions\CircularDependencyException;
use Marko\Core\Exceptions\CommandException;
use Marko\Core\Exceptions\DiscoveryCacheException;
use Marko\Core\Exceptions\EventException;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Exceptions\PreferenceConflictException;
use Marko\Routing\Exceptions\RouteConflictException;
use Marko\Routing\Exceptions\RouteException;
use Marko\Testing\BootedApplications;
use Marko\Testing\TestApplication;
use Psr\Container\ContainerExceptionInterface;
use ReflectionException;
use RuntimeException;

/**
 * Runs console commands through a booted Marko application in process, with the
 * application's real CommandRunner, and hands back the exit code and the output.
 */
readonly class TestConsole
{
    public function __construct(
        private Application $application,
    ) {}

    /**
     * Boot the application at $basePath (the project root holding vendor/, app/ and config/).
     *
     * The application is shut down after the test (see {@see BootedApplications}).
     *
     * @throws ModuleException|CircularDependencyException|BindingConflictException|BindingException|PluginException|PreferenceConflictException|EventException|ContainerExceptionInterface|RouteException|RouteConflictException|CommandException|ReflectionException|RuntimeException|DiscoveryCacheException|ArgumentException|ArgumentConflictException|ConfigNotFoundException
     */
    public static function boot(
        string $basePath,
    ): self {
        return new self(TestApplication::boot($basePath));
    }

    /**
     * Run commands through an application that is already booted. The caller booted it,
     * so the caller shuts it down.
     */
    public static function forApplication(
        Application $application,
    ): self {
        return new self($application);
    }

    /**
     * Run a command and collect its exit code and output.
     *
     * $arguments are the tokens as typed on the command line: `['--once', '--queue=emails', 'name']`.
     * `--no-interaction` is always passed, so a test never waits for the terminal. A
     * FakeConfirmationPrompter the test swapped in still answers, as it does not read the option.
     *
     * An exception of the command propagates, and an unknown command throws the runner's
     * CommandException.
     *
     * @param list<string> $arguments
     * @throws CommandException|ContainerExceptionInterface
     */
    public function run(
        string $command,
        array $arguments = [],
    ): CommandResult {
        $stdout = fopen('php://memory', 'w+');
        $stderr = fopen('php://memory', 'w+');

        // The error output stays in the container until the test ends: restoring it right after the
        // command would also drop services the command opened first, such as an in-memory database.
        $container = $this->application->container->get(Container::class);
        BootedApplications::afterTest($container->swap(ErrorOutput::class, new ErrorOutput($stderr)));

        $exitCode = $this->application->commandRunner->run(
            $command,
            new Input(['marko', $command, '--no-interaction', ...$arguments]),
            new Output($stdout),
        );

        return new CommandResult($command, $exitCode, $this->contents($stdout), $this->contents($stderr));
    }

    /**
     * @param resource $stream
     */
    private function contents(
        mixed $stream,
    ): string {
        rewind($stream);

        return (string) stream_get_contents($stream);
    }
}
