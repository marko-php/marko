<?php

declare(strict_types=1);

namespace Test\MissingAttributeArgumentModules\ResolverParameterArgument;

use Marko\NonExistentPackage\Names;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;
use Test\MissingAttributeArgument\ResolvesLabel;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class ReportsController
{
    #[Get('/maa/collect/reports')]
    public function show(
        #[ResolvesLabel(Names::REPORTS)] string $label,
    ): Response {
        return new Response($label);
    }
}
