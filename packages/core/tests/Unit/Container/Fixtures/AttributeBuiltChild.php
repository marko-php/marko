<?php

declare(strict_types=1);

namespace Marko\Core\Tests\Unit\Container\Fixtures;

readonly class AttributeBuiltChild extends AttributeBuilt
{
    public function __construct(
        string $label = 'autowired',
    ) {
        parent::__construct($label);
    }
}
