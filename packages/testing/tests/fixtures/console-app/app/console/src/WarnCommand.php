<?php

declare(strict_types=1);

namespace Marko\Testing\Tests\ConsoleApp;

use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandInterface;
use Marko\Core\Command\ErrorOutput;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;

#[Command(name: 'fixture:warn', description: 'Writes to both outputs and fails')]
readonly class WarnCommand implements CommandInterface
{
    public function __construct(
        private ErrorOutput $errorOutput,
    ) {}

    public function execute(
        Input $input,
        Output $output,
    ): int {
        $output->writeLine('Partly done');
        $this->errorOutput->writeLine('Something is wrong');

        return 3;
    }
}
