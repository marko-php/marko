<?php

declare(strict_types=1);

namespace Test\ComposedAttributes;

use Marko\Core\Attributes\Preference;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
#[Preference(replaces: OverrideParentController::class)]
class OverrideChildController extends OverrideParentController
{
    #[Get('/ca/override/edit')]
    public function edit(): Response
    {
        return new Response('child');
    }
}
