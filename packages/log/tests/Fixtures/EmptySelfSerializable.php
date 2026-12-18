<?php

declare(strict_types=1);

namespace Marko\Log\Tests\Fixtures;

use JsonSerializable;

/**
 * Answers jsonSerialize() with itself and has no property that is set.
 */
class EmptySelfSerializable implements JsonSerializable
{
    public function jsonSerialize(): self
    {
        return $this;
    }
}
