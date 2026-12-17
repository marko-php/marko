<?php

declare(strict_types=1);

namespace Test\ParameterAttributes;

use Marko\Routing\Attributes\FromQuery;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;
use Marko\Routing\Tests\ParameterAttribute\Post;
use Marko\Routing\Tests\ParameterAttribute\ResolvesPost;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class ResolverAndQueryController
{
    #[Get('/items/{id}')]
    public function action(
        #[ResolvesPost] #[FromQuery] ?Post $post = null,
    ): Response {
        return new Response('ok');
    }
}
