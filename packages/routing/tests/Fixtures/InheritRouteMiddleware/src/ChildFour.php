<?php

declare(strict_types=1);

namespace Test\InheritRouteMiddleware;

use Marko\Core\Attributes\Preference;
use Marko\Routing\Attributes\InheritRoute;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Http\Response;
use Test\InheritedMethodMiddleware\AuditMiddleware;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
#[Preference(replaces: ParentFour::class)]
class ChildFour extends ParentFour
{
    #[InheritRoute]
    #[Middleware(AuditMiddleware::class)]
    public function edit(): Response
    {
        return new Response('ok');
    }
}
