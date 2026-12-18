<?php

declare(strict_types=1);

namespace Marko\Log\Tests\Fixtures;

use Marko\Core\Attributes\Hidden;

class HiddenPlain
{
    public string $name = 'ada';

    #[Hidden]
    public string $internalNote = 'hidden-value-123';
}
