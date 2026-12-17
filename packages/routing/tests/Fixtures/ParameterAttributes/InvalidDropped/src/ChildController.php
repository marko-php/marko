<?php

declare(strict_types=1);

namespace Test\ParameterAttributes\InvalidDropped;

use Marko\Core\Attributes\Preference;
use Marko\Routing\Attributes\InheritRoute;
use Marko\Routing\Http\Response;
use Marko\Routing\Tests\ParameterAttribute\Post;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
#[Preference(replaces: BaseController::class)]
class ChildController extends BaseController
{
    #[InheritRoute]
    public function action(
        ?Post $post = null,
    ): Response {
        return new Response('child');
    }
}
