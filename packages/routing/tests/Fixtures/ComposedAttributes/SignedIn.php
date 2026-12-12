<?php

declare(strict_types=1);

namespace Test\ComposedAttributes;

use Attribute;
use Marko\Routing\Attributes\Middleware;
use Test\InheritedMethodMiddleware\AuditMiddleware;
use Test\InheritedMethodMiddleware\GuardMiddleware;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
readonly class SignedIn extends Middleware
{
    public function __construct()
    {
        parent::__construct([GuardMiddleware::class, AuditMiddleware::class]);
    }
}
