<?php

declare(strict_types=1);

namespace Test\ParameterAttributes\UnknownMarko;

use Marko\NotInstalled\Attributes\MissingAttribute;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;
use Marko\Routing\Tests\ParameterAttribute\Post;

/**
 * The attribute is in a Marko package that is not installed.
 *
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class UnknownMarkoController
{
    #[Get('/items/{id}')]
    public function action(
        #[MissingAttribute] ?Post $post = null,
    ): Response {
        return new Response('ok');
    }
}
