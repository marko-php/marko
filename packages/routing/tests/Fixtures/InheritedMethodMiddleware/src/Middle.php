<?php

declare(strict_types=1);

namespace Test\InheritedMethodMiddleware;

use Marko\Core\Attributes\Preference;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
#[Preference(replaces: Grandparent::class)]
class Middle extends Grandparent
{
    #[Get('/inherit/tiers')]
    #[Middleware(AuditMiddleware::class)]
    public function action(): Response
    {
        return new Response('ok');
    }
}
