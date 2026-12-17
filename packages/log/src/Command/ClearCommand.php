<?php

declare(strict_types=1);

namespace Marko\Log\Command;

use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandInterface;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Log\Config\LogConfig;
use Marko\Log\Exceptions\InsecureLogPathException;
use Marko\Log\Exceptions\InvalidLogConfigException;
use Marko\Log\LogRetention;
use Psr\Clock\ClockInterface;

/** @noinspection PhpUnused */
#[Command(name: 'log:clear', description: 'Clear old log files', destructive: true, options: ['days'])]
readonly class ClearCommand implements CommandInterface
{
    public function __construct(
        private LogConfig $config,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws ConfigNotFoundException|InsecureLogPathException|InvalidLogConfigException
     */
    public function execute(
        Input $input,
        Output $output,
    ): int {
        $days = $this->parseDaysOption($input);
        $logPath = $this->config->path();

        if (!is_dir($logPath)) {
            $output->writeLine("Log directory does not exist: $logPath");

            return 0;
        }

        if ($days === 0) {
            $output->writeLine(
                'Nothing deleted: log.max_files is 0, which keeps every log file. Use --days=N to clear files older than N days once.',
            );

            return 0;
        }

        $retention = new LogRetention($days, $this->clock);
        $deletedCount = 0;

        $files = glob($logPath . '/*.log');

        if ($files === false) {
            $output->writeLine("Failed to read log directory: $logPath");

            return 1;
        }

        foreach ($files as $file) {
            if (
                $retention->isExpired($file)
                && unlink($file)
            ) {
                $deletedCount++;
            }
        }

        $output->writeLine("Deleted $deletedCount log file(s) older than $days days.");

        return 0;
    }

    /**
     * @throws ConfigNotFoundException|InvalidLogConfigException
     */
    private function parseDaysOption(
        Input $input,
    ): int {
        $days = $input->getOption('days');

        return $days === null ? $this->config->maxFiles() : max(1, (int) $days);
    }
}
