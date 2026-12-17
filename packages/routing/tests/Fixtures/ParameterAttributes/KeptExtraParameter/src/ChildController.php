<?php

declare(strict_types=1);

namespace Test\ParameterAttributes\KeptExtraParameter;

use Marko\Core\Attributes\Preference;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;
use Marko\Routing\Tests\ParameterAttribute\Post;
use Marko\Routing\Tests\ParameterAttribute\ResolvesPost;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
#[Preference(replaces: BaseController::class)]
class ChildController extends BaseController
{
    #[Get('/items/{id}')]
    public function action(
        #[ResolvesPost] ?Post $post = null,
        int $page = 1,
    ): Response {
        return new Response('child');
    }
}
