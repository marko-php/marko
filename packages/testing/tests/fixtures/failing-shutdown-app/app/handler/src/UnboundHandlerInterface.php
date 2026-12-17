<?php

declare(strict_types=1);

namespace Marko\Testing\Tests\FailingShutdownApp;

interface UnboundHandlerInterface
{
    public function unregister(): void;
}
