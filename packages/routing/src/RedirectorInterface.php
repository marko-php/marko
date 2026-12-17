<?php

declare(strict_types=1);

namespace Marko\Routing;

use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Routing\Exceptions\UrlGenerationException;
use Marko\Routing\Http\Response;

interface RedirectorInterface
{
    /**
     * Redirect to a named route.
     *
     * The Location header is a path, not an absolute URL, so it works without APP_URL.
     * The default status is 303, which always turns into a GET after a form post.
     *
     * @param array<string, mixed> $parameters Same as UrlGeneratorInterface::route()
     * @throws UrlGenerationException|ConfigNotFoundException
     */
    public function toRoute(
        string $name,
        array $parameters = [],
        int $status = 303,
    ): Response;
}
