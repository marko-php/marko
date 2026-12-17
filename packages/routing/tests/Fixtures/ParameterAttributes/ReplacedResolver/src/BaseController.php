<?php

declare(strict_types=1);

namespace Test\ParameterAttributes\ReplacedResolver;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;
use Marko\Routing\Tests\ParameterAttribute\Post;
use Marko\Routing\Tests\ParameterAttribute\RejectsParameter;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class BaseController
{
    #[Get('/items/{id}')]
    public function action(
        #[RejectsParameter] ?Post $post = null,
    ): Response {
        return new Response('ok');
    }
}
