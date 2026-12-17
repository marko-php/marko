<?php

declare(strict_types=1);

use Marko\Database\Connection\ConnectionInterface;

// The two specs depend on running in this order. Pest.php gives both the refresh hooks.
it('inserts a widget in a refreshed test', function (): void {
    $connection = $this->database->application()->container->get(ConnectionInterface::class);
    $connection->execute('INSERT INTO widgets (id) VALUES (1)');

    expect($connection->query('SELECT id FROM widgets'))->toHaveCount(1);
});

it('finds no widget in the next refreshed test', function (): void {
    $connection = $this->database->application()->container->get(ConnectionInterface::class);

    expect($connection->query('SELECT id FROM widgets'))->toBeEmpty();
});
