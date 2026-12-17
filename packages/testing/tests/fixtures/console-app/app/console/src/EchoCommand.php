<?php

declare(strict_types=1);

namespace Marko\Testing\Tests\ConsoleApp;

use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandInterface;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;

#[Command(name: 'fixture:echo', description: 'Writes back what it was given', flags: ['once'], options: ['queue'])]
readonly class EchoCommand implements CommandInterface
{
    public function execute(
        Input $input,
        Output $output,
    ): int {
        $once = $input->hasOption('once') ? 'yes' : 'no';
        $queue = $input->getOption('queue') ?? 'none';
        $name = $input->getArgument(0) ?? 'nobody';
        $interactive = $input->isInteractive() ? 'yes' : 'no';

        $output->writeLine("once=$once queue=$queue name=$name interactive=$interactive");

        return 0;
    }
}
