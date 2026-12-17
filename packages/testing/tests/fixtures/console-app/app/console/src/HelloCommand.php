<?php

declare(strict_types=1);

namespace Marko\Testing\Tests\ConsoleApp;

use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandInterface;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;

#[Command(name: 'fixture:hello', description: 'Writes a greeting')]
readonly class HelloCommand implements CommandInterface
{
    public function execute(
        Input $input,
        Output $output,
    ): int {
        $output->writeLine('Hello from the fixture');

        return 0;
    }
}
