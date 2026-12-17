<?php

declare(strict_types=1);

namespace Test\BindEntity\OtherEntity;

use Marko\Database\Attributes\BindEntity;
use Marko\Database\Tests\Attributes\BeShow;
use Marko\Database\Tests\Attributes\BeSmallShowRepository;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

/**
 * @noinspection PhpUnused - Actions are invoked by the router
 */
class OtherEntityController
{
    #[Get('/shows/{show}')]
    public function action(
        #[BindEntity(BeSmallShowRepository::class)] BeShow $show,
    ): Response {
        return new Response('ok');
    }
}
