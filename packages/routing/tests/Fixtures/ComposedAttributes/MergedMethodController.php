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
class MergedMethodController
{
    #[Get('/ca/merged-method')]
    #[Middleware([RouteOnlyMiddleware::class, AuditMiddleware::class])]
    #[SignedIn]
    public function index(): Response
    {
        return new Response('ok');
    }
}
