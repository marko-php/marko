<?php

declare(strict_types=1);

namespace Marko\Log\Tests\Fixtures;

use JsonSerializable;
use Stringable;

/**
 * Answers jsonSerialize() with itself and has a string form.
 */
class StringableSelfSerializable implements JsonSerializable, Stringable
{
    public string $title = 'Draft';

    public function jsonSerialize(): self
    {
        return $this;
    }

    public function __toString(): string
    {
        return 'Order #5';
    }
}
