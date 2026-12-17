<?php

declare(strict_types=1);

namespace Marko\Filesystem\Local\Upload;

use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Attributes\Put;
use Marko\Routing\Http\Response;

/**
 * The route a browser sends the parts of a direct upload to. ReceivePartMiddleware answers every
 * request, so the action is never reached.
 *
 * It uses routing only through attributes and type hints, so it loads without marko/routing.
 */
readonly class ReceivePartController
{
    /**
     * @throws FilesystemException
     */
    #[Put('/_storage/part', name: 'filesystem.local.part')]
    #[Middleware(ReceivePartMiddleware::class)]
    public function receive(): Response
    {
        throw new FilesystemException(
            message: 'The part route was reached without its middleware',
            context: 'ReceivePartMiddleware answers every request to ' . self::class . '::receive() and never calls the next handler',
            suggestion: 'Check that nothing replaced the route middleware of the route filesystem.local.part',
        );
    }
}
