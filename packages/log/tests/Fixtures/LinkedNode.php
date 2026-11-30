<?php

declare(strict_types=1);

namespace Marko\Log\Tests\Fixtures;

/**
 * An object that can point back at itself, to build reference cycles.
 */
class LinkedNode
{
    public function __construct(
        public readonly string $name,
        public ?LinkedNode $next = null,
    ) {}
}
