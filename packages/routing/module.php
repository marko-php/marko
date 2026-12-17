<?php

declare(strict_types=1);

use Marko\Routing\Discovery\HttpExceptionResponderCacheContributor;
use Marko\Routing\Http\UnhandledExceptionHandler;
use Marko\Routing\Http\UnhandledExceptionHandlerInterface;
use Marko\Routing\RouteCacheContributor;
use Marko\Routing\Signing\HmacUrlSigner;
use Marko\Routing\Signing\UrlSignerInterface;
use Marko\Routing\UrlGenerator;
use Marko\Routing\UrlGeneratorInterface;

return [
    'bindings' => [
        UnhandledExceptionHandlerInterface::class => UnhandledExceptionHandler::class,
    ],
    'singletons' => [
        UrlGeneratorInterface::class => UrlGenerator::class,
        UrlSignerInterface::class => HmacUrlSigner::class,
    ],
    'discovery' => [
        RouteCacheContributor::class,
        HttpExceptionResponderCacheContributor::class,
    ],
];
