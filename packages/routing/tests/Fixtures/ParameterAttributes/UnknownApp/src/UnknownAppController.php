<?php

declare(strict_types=1);

namespace Test\ParameterAttributes\UnknownApp;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;
use Marko\Routing\Tests\ParameterAttribute\Post;

/**
 * The attribute has no `use` statement, so PHP looks for it in this namespace and never finds it.
 *
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class UnknownAppController
{
    #[Get('/items/{id}')]
    public function action(
        #[MissingAttribute] ?Post $post = null,
    ): Response {
        return new Response('ok');
    }
}
