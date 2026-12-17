<?php

declare(strict_types=1);

namespace Test\ParameterAttributes\KeptOtherResolver;

use Marko\Core\Attributes\Preference;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;
use Marko\Routing\Tests\ParameterAttribute\Post;
use Marko\Routing\Tests\ParameterAttribute\ReturnsNull;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
#[Preference(replaces: BaseController::class)]
class ChildController extends BaseController
{
    #[Get('/items/{id}')]
    public function action(
        #[ReturnsNull] ?Post $post = null,
    ): Response {
        return new Response('child');
    }
}
