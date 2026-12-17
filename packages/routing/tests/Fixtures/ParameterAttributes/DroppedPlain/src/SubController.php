<?php

declare(strict_types=1);

namespace Test\ParameterAttributes\DroppedPlain;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;
use Marko\Routing\Tests\ParameterAttribute\Post;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class SubController extends BaseController
{
    #[Get('/items/{id}')]
    public function action(
        ?Post $post = null,
    ): Response {
        return new Response('child');
    }
}
