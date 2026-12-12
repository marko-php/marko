<?php

declare(strict_types=1);

namespace Test\ComposedAttributes;

use Attribute;
use Marko\Routing\Attributes\WithoutMiddleware;
use Test\InheritedMethodMiddleware\GuardMiddleware;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
readonly class WithoutGuard extends WithoutMiddleware
{
    public function __construct()
    {
        parent::__construct(GuardMiddleware::class);
    }
}
