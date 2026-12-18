<?php

declare(strict_types=1);

namespace Marko\Log\Tests\Fixtures;

use JsonSerializable;
use Marko\Core\Attributes\Hidden;
use Marko\Core\Exceptions\HiddenPropertyException;
use Marko\Core\Support\HiddenProperties;
use Stringable;

/**
 * Written as JSON the way an entity is, and has a string form.
 */
class StringableHiddenSerializable implements JsonSerializable, Stringable
{
    public string $name = 'ada';

    #[Hidden]
    public string $internalNote = 'hidden-value-123';

    /**
     * @throws HiddenPropertyException
     */
    public function jsonSerialize(): object
    {
        return HiddenProperties::omit($this);
    }

    public function __toString(): string
    {
        return 'Order #5';
    }
}
