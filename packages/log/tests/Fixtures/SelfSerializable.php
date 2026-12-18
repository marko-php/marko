<?php

declare(strict_types=1);

namespace Marko\Log\Tests\Fixtures;

use JsonSerializable;

/**
 * Answers jsonSerialize() with itself, as an entity without hidden properties does.
 */
class SelfSerializable implements JsonSerializable
{
    public string $title = 'Draft';

    public function jsonSerialize(): self
    {
        return $this;
    }
}
