<?php

declare(strict_types=1);

namespace Marko\Log\Tests\Fixtures;

use JsonSerializable;
use RuntimeException;

class BrokenSerializable implements JsonSerializable
{
    public function jsonSerialize(): never
    {
        throw new RuntimeException('cannot serialize');
    }
}
