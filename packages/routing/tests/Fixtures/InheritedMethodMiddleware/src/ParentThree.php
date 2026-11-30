<?php

declare(strict_types=1);

namespace Test\InheritedMethodMiddleware;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\WithoutMiddleware;
use Marko\Routing\Http\Response;
use Test\StatelessModule\FirstGlobalMiddleware;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class ParentThree
{
    #[Get('/inherit/z')]
    #[WithoutMiddleware(FirstGlobalMiddleware::class)]
    public function action(): Response
    {
        return new Response('ok');
    }
}
