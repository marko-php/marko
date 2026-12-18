<?php

declare(strict_types=1);

namespace Marko\Core\Tests\Unit\Support\Fixtures\Other;

use Attribute;

#[Attribute(Attribute::TARGET_PROPERTY)]
class Hidden {}

class OtherHidden
{
    #[Hidden]
    public string $note = 'x';

    #[Missing]
    public string $other = 'y';
}

class OtherProbe
{
    #[Probe]
    public string $probed = 'z';
}
