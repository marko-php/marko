<?php

declare(strict_types=1);

namespace Marko\Log\Tests\Fixtures;

use Marko\Core\Attributes\Hidden;

/**
 * A linked node with a hidden property, to build reference cycles.
 */
class LinkedHidden
{
    #[Hidden]
    public string $internalNote = 'hidden-value-123';

    public function __construct(
        public readonly string $name,
        public ?LinkedHidden $next = null,
    ) {}
}
