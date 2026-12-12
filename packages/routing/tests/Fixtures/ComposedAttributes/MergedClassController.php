<?php

declare(strict_types=1);

namespace Test\ComposedAttributes;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Http\Response;
use Test\InheritedMethodMiddleware\AuditMiddleware;
use Test\StatelessModule\RouteOnlyMiddleware;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
#[Middleware([RouteOnlyMiddleware::class, AuditMiddleware::class])]
#[SignedIn]
class MergedClassController
{
    #[Get('/ca/merged-class')]
    public function index(): Response
    {
        return new Response('ok');
    }
}
