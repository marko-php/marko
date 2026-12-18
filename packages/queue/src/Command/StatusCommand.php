<?php

declare(strict_types=1);

namespace Marko\Queue\Command;

use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandInterface;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Core\Module\DriverInspector;
use Marko\Queue\FailedJobRepositoryInterface;
use Marko\Queue\QueueConfig;
use Marko\Queue\QueueInterface;

/** @noinspection PhpUnused */
#[Command(name: 'queue:status', description: 'Show queue statistics')]
readonly class StatusCommand implements CommandInterface
{
    public function __construct(
        private QueueConfig $config,
        private QueueInterface $queue,
        private FailedJobRepositoryInterface $failedJobRepository,
        private DriverInspector $driverInspector,
    ) {}

    public function execute(
        Input $input,
        Output $output,
    ): int {
        $output->writeLine("Queue Driver: {$this->driverInspector->inspect($this->queue)->label()}");
        $output->writeLine("Queue Name: {$this->config->queue()}");
        $output->writeLine("Pending Jobs: {$this->queue->size()}");
        $output->writeLine("Failed Jobs: {$this->failedJobRepository->count()}");

        return 0;
    }
}
