<?php

declare(strict_types=1);

namespace Marko\Log\Tests\Fixtures;

use JsonSerializable;
use Marko\Core\Attributes\Hidden;
use Marko\Core\Exceptions\HiddenPropertyException;
use Marko\Core\Support\HiddenProperties;

/**
 * A linked node written as JSON the way an entity is, to build reference cycles.
 */
class LinkedHiddenSerializable implements JsonSerializable
{
    #[Hidden]
    public string $internalNote = 'hidden-value-123';

    public function __construct(
        public readonly string $name,
        public ?LinkedHiddenSerializable $next = null,
    ) {}

    /**
     * @throws HiddenPropertyException
     */
    public function jsonSerialize(): object
    {
        return HiddenProperties::omit($this);
    }
}
