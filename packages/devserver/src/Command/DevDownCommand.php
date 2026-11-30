<?php

declare(strict_types=1);

namespace Marko\DevServer\Command;

use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandInterface;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\DevServer\Detection\DockerDetector;
use Marko\DevServer\Process\PidFile;

/** @noinspection PhpUnused */
#[Command(name: 'dev:down', description: 'Stop the development environment', aliases: ['down'])]
readonly class DevDownCommand implements CommandInterface
{
    public function __construct(
        private ConfigRepositoryInterface $config,
        private DockerDetector $dockerDetector,
        private PidFile $pidFile,
    ) {}

    /**
     * @throws ConfigNotFoundException
     */
    public function execute(
        Input $input,
        Output $output,
    ): int {
        $entries = $this->pidFile->read();
        $dockerHandled = false;

        if ($entries === []) {
            // No PID file — still check if Docker needs stopping
            $downCommand = $this->resolveDockerDownCommand();
            if ($downCommand !== null) {
                $output->writeLine('Stopping development environment...');
                $output->writeLine("  Stopping Docker: $downCommand");
                exec($downCommand);
                $output->writeLine('Development environment stopped.');

                return 0;
            }

            $output->writeLine('No development services running.');

            return 0;
        }

        foreach ($entries as $entry) {
            if ($entry->name === 'docker') {
                $downCommand = $this->resolveDockerDownCommand();
                if ($downCommand !== null) {
                    $output->writeLine("  Stopping Docker: $downCommand");
                    exec($downCommand);
                } else {
                    $stored = preg_replace('/[[:cntrl:]]/', '', $entry->command);
                    $output->writeLine('  Docker was started from the dev file with: ' . $stored);
                    $output->writeLine(
                        '  The current dev.docker config gives no down command, so stop it yourself (for example `docker compose down` in the project).',
                    );
                }
                $dockerHandled = true;
            } elseif ($entry->pid <= 1) {
                $output->writeLine("  $entry->name has an invalid PID $entry->pid in the dev file; not signalled.");
            } elseif ($this->pidFile->isRunning($entry->pid)) {
                if ($this->pidFile->ownsProcessGroup($entry->pid)) {
                    $output->writeLine("  Stopping $entry->name (PID $entry->pid)...");
                    $this->pidFile->killProcessGroup($entry->pid);
                } else {
                    $output->writeLine(
                        "  $entry->name (PID $entry->pid) is not a process devserver started; not signalled (stale entry).",
                    );
                }
            } else {
                $output->writeLine("  $entry->name (PID $entry->pid) already stopped.");
            }
        }

        // If PID file had no docker entry but Docker is configured, stop it
        if (!$dockerHandled) {
            $downCommand = $this->resolveDockerDownCommand();
            if ($downCommand !== null) {
                $output->writeLine("  Stopping Docker: $downCommand");
                exec($downCommand);
            }
        }

        $this->pidFile->clear();
        $output->writeLine('Development environment stopped.');

        return 0;
    }

    /**
     * @throws ConfigNotFoundException
     */
    private function resolveDockerDownCommand(): ?string
    {
        $dockerConfig = $this->config->get('dev.docker');

        if ($dockerConfig === false) {
            return null;
        }

        if (is_string($dockerConfig)) {
            return (string) preg_replace('/ up( -d)?$/', ' down', $dockerConfig);
        }

        return $this->dockerDetector->detect()['downCommand'] ?? null;
    }
}
