<?php

declare(strict_types=1);

namespace Test\ParameterAttributes\UnroutedMethod;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

/**
 * The attribute on the helper has no `use` statement, but the helper has no route.
 *
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class UnroutedMethodController
{
    #[Get('/items/{id}')]
    public function action(): Response
    {
        return new Response('ok');
    }

    public function helper(
        #[MissingAttribute] ?string $value = null,
    ): ?string {
        return $value;
    }
}
