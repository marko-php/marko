<?php

declare(strict_types=1);

namespace Marko\Testing\Tests\ConsoleApp;

use LogicException;
use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandInterface;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;

#[Command(name: 'fixture:explode', description: 'Throws')]
readonly class ExplodeCommand implements CommandInterface
{
    /**
     * @throws LogicException
     */
    public function execute(
        Input $input,
        Output $output,
    ): int {
        throw new LogicException('The fixture command exploded');
    }
}
