<?php

declare(strict_types=1);

namespace Test\InheritRouteMiddleware;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Http\Response;
use Test\InheritedMethodMiddleware\AuditMiddleware;
use Test\InheritedMethodMiddleware\GuardMiddleware;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
#[Middleware(GuardMiddleware::class)]
class ParentFive
{
    #[Get('/ir/five/edit')]
    #[Middleware(AuditMiddleware::class)]
    public function edit(): Response
    {
        return new Response('ok');
    }
}
