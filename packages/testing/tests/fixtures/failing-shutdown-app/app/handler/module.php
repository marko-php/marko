<?php

declare(strict_types=1);

use Marko\Testing\Tests\FailingShutdownApp\UnboundHandlerInterface;

return [
    'shutdown' => function (UnboundHandlerInterface $handler): void {
        $handler->unregister();
    },
];
