<?php

declare(strict_types=1);

namespace Test\ComposedAttributes;

use Attribute;
use Marko\Routing\Attributes\RoutePrefix;

#[Attribute(Attribute::TARGET_CLASS)]
readonly class ApiPrefix extends RoutePrefix
{
    public function __construct()
    {
        parent::__construct('/api/v1', 'api.v1.');
    }
}
