<?php

declare(strict_types=1);

use Marko\Database\Connection\ConnectionInterface;

it('migrates the database of its worker in the second spec', function (): void {
    recordWorkerDatabase($this->database);

    expect($this->database->application()->container->get(ConnectionInterface::class)->query('SELECT id FROM widgets'))
        ->toBeEmpty();
});
