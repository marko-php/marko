<?php

declare(strict_types=1);

use Marko\Routing\Discovery\HttpExceptionResponderCacheContributor;
use Marko\Routing\Http\UnhandledExceptionHandler;
use Marko\Routing\Http\UnhandledExceptionHandlerInterface;
use Marko\Routing\Redirector;
use Marko\Routing\RedirectorInterface;
use Marko\Routing\RouteCacheContributor;
use Marko\Routing\Signing\HmacUrlSigner;
use Marko\Routing\Signing\UrlSignerInterface;
use Marko\Routing\UrlGenerator;
use Marko\Routing\UrlGeneratorInterface;

return [
    // A fallback, so a package or app that binds its own handler replaces it without a conflict.
    'fallbacks' => [
        UnhandledExceptionHandlerInterface::class => UnhandledExceptionHandler::class,
    ],
    'singletons' => [
        UrlGeneratorInterface::class => UrlGenerator::class,
        RedirectorInterface::class => Redirector::class,
        UrlSignerInterface::class => HmacUrlSigner::class,
    ],
    'discovery' => [
        RouteCacheContributor::class,
        HttpExceptionResponderCacheContributor::class,
    ],
];
