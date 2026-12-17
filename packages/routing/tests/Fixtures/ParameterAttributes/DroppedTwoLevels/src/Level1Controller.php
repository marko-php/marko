<?php

declare(strict_types=1);

namespace Test\ParameterAttributes\DroppedTwoLevels;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;
use Marko\Routing\Tests\ParameterAttribute\Post;
use Marko\Routing\Tests\ParameterAttribute\ResolvesPost;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class Level1Controller
{
    #[Get('/items/{id}')]
    public function action(
        #[ResolvesPost] ?Post $post = null,
    ): Response {
        return new Response('ok');
    }
}
