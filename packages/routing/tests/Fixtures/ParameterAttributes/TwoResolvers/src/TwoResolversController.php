<?php

declare(strict_types=1);

namespace Test\ParameterAttributes;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;
use Marko\Routing\Tests\ParameterAttribute\Post;
use Marko\Routing\Tests\ParameterAttribute\ResolvesPost;
use Marko\Routing\Tests\ParameterAttribute\ReturnsNull;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class TwoResolversController
{
    #[Get('/items/{id}')]
    public function action(
        #[ReturnsNull] #[ResolvesPost] ?Post $post = null,
    ): Response {
        return new Response('ok');
    }
}
