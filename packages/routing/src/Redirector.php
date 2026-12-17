<?php

declare(strict_types=1);

namespace Marko\Routing;

use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Routing\Exceptions\UrlGenerationException;
use Marko\Routing\Http\Response;

readonly class Redirector implements RedirectorInterface
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {}

    /**
     * @param array<string, mixed> $parameters
     * @throws UrlGenerationException|ConfigNotFoundException
     */
    public function toRoute(
        string $name,
        array $parameters = [],
        int $status = 303,
    ): Response {
        return Response::redirect(
            $this->urlGenerator->route($name, $parameters),
            $status,
        );
    }
}
