<?php

declare(strict_types=1);

namespace Test\InheritedMethodMiddleware;

use Marko\Core\Attributes\Preference;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
#[Preference(replaces: ParentThree::class)]
class ChildThree extends ParentThree
{
    #[Get('/inherit/z')]
    public function action(): Response
    {
        return new Response('ok');
    }
}
