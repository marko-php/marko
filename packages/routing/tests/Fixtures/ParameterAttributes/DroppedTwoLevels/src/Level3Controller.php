<?php

declare(strict_types=1);

namespace Test\ParameterAttributes\DroppedTwoLevels;

use Marko\Core\Attributes\Preference;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;
use Marko\Routing\Tests\ParameterAttribute\Post;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
#[Preference(replaces: Level1Controller::class)]
class Level3Controller extends Level2Controller
{
    #[Get('/items/{id}')]
    public function action(
        ?Post $post = null,
    ): Response {
        return new Response('level 3');
    }
}
