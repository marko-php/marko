<?php

declare(strict_types=1);

namespace Test\ParameterAttributes\DroppedTwoLevels;

use Marko\Routing\Http\Response;
use Marko\Routing\Tests\ParameterAttribute\Post;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class Level2Controller extends Level1Controller
{
    public function action(
        ?Post $post = null,
    ): Response {
        return new Response('level 2');
    }
}
