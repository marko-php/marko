<?php

declare(strict_types=1);

namespace Marko\Log\Tests\Fixtures;

use Marko\Core\Attributes\Hidden;

class MisplacedHidden
{
    public string $name = 'ada';

    /** @noinspection PhpUnused - Read through reflection */
    #[Hidden]
    private string $internalNote = 'hidden-value-123';
}
