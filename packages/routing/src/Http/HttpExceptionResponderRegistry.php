<?php

declare(strict_types=1);

namespace Marko\Routing\Http;

use Marko\Core\Container\ContainerInterface;
use Marko\Core\Contracts\ResettableInterface;
use Marko\Core\Exceptions\HttpExceptionInterface;
use Marko\Routing\Discovery\HttpExceptionResponderDefinition;
use Override;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

/**
 * The #[HttpExceptionResponder] classes the ExceptionRenderer asks before its
 * default rendering.
 *
 * RoutingBootstrapper builds it from the discovery cache or a module scan.
 * Each responder is built through the container the first time an exception
 * matches its filters and kept until reset(), so responders can inject their
 * dependencies without slowing every boot and a responder that never matches
 * is never built.
 */
class HttpExceptionResponderRegistry implements ResettableInterface
{
    /** @var array<int, HttpExceptionResponderInterface> Built responders, keyed by definition index */
    private array $built = [];

    /**
     * @param array<int, HttpExceptionResponderDefinition> $definitions In priority order, highest first
     */
    public function __construct(
        private readonly ContainerInterface $container,
        private readonly array $definitions = [],
    ) {}

    /**
     * The responders in priority order, highest first.
     *
     * @return array<int, HttpExceptionResponderInterface>
     * @throws ContainerExceptionInterface|NotFoundExceptionInterface
     */
    public function responders(): array
    {
        $responders = [];

        foreach (array_keys($this->definitions) as $index) {
            $responders[] = $this->responderAt($index);
        }

        return $responders;
    }

    /**
     * The first matching responder's non-null response, or null when none
     * matches or every matching responder passes.
     *
     * @throws ContainerExceptionInterface|NotFoundExceptionInterface
     */
    public function respond(
        HttpExceptionInterface $exception,
        Request $request,
    ): ?Response {
        foreach ($this->definitions as $index => $definition) {
            if (!$definition->matches($exception, $request)) {
                continue;
            }

            $response = $this->responderAt($index)->respond($exception, $request);

            if ($response !== null) {
                return $response;
            }
        }

        return null;
    }

    /**
     * Forget the built responders, so the next exception resolves them from
     * the container again. A long-running worker would otherwise keep a
     * responder that holds the state of an earlier request.
     */
    #[Override]
    public function reset(): void
    {
        $this->built = [];
    }

    /**
     * @throws ContainerExceptionInterface|NotFoundExceptionInterface
     */
    private function responderAt(
        int $index,
    ): HttpExceptionResponderInterface {
        if (!isset($this->built[$index])) {
            /** @var HttpExceptionResponderInterface $responder */
            $responder = $this->container->get($this->definitions[$index]->className);
            $this->built[$index] = $responder;
        }

        return $this->built[$index];
    }
}
