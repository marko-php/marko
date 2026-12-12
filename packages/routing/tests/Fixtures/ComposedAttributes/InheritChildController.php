<?php

declare(strict_types=1);

namespace Test\ComposedAttributes;

use Marko\Core\Attributes\Preference;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
#[Preference(replaces: DisableParentController::class)]
class InheritChildController extends DisableParentController
{
    #[KeepParentRoute]
    public function edit(): Response
    {
        return new Response('child');
    }
}
