<?php

declare(strict_types=1);

namespace Test\ParameterAttributes\KeptPrivateParent;

use Marko\Routing\Http\Response;
use Marko\Routing\Tests\ParameterAttribute\Post;
use Marko\Routing\Tests\ParameterAttribute\ResolvesPost;

class BaseController
{
    /**
     * @noinspection PhpUnusedPrivateMethodInspection - A private method is not overridden
     */
    private function action(
        #[ResolvesPost] ?Post $post = null,
    ): Response {
        return new Response('base');
    }
}
