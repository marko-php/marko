<?php

declare(strict_types=1);

namespace Marko\Log\Tests\Fixtures;

use JsonSerializable;
use Marko\Core\Attributes\Hidden;
use Marko\Core\Exceptions\HiddenPropertyException;
use Marko\Core\Support\HiddenProperties;

/**
 * Written as JSON the way an entity is, and has nothing but hidden values.
 */
class OnlyHiddenSerializable implements JsonSerializable
{
    #[Hidden]
    public string $internalNote = 'hidden-value-123';

    /**
     * @throws HiddenPropertyException
     */
    public function jsonSerialize(): object
    {
        return HiddenProperties::omit($this);
    }
}
