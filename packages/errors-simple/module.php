<?php

declare(strict_types=1);

use Marko\Core\Container\ContainerInterface;
use Marko\Core\Error\BootstrapErrorHandler;
use Marko\Errors\Contracts\DeprecationLogInterface;
use Marko\Errors\Contracts\ErrorHandlerInterface;
use Marko\ErrorsSimple\BootDeprecationRecorder;
use Marko\ErrorsSimple\FileDeprecationLog;
use Marko\ErrorsSimple\SimpleErrorHandler;

// Marko-specific configuration for this module.
// Name and version come from composer.json.

return [
    // Fallbacks, so any module binding one of the interfaces (marko/errors-advanced, another package
    // or the app) replaces the default without a binding conflict
    'fallbacks' => [
        ErrorHandlerInterface::class => SimpleErrorHandler::class,
        DeprecationLogInterface::class => FileDeprecationLog::class,
    ],
    // The handler is shared so the shutdown callback unregisters the instance boot registered. The
    // log is shared because what it has written and reported is remembered in the instance
    'singletons' => [
        ErrorHandlerInterface::class,
        DeprecationLogInterface::class,
    ],
    'boot' => function (ContainerInterface $container, BootstrapErrorHandler $bootstrapErrorHandler) {
        // Get the error handler and register it in place of core's bootstrap
        // handler, so the bootstrap handler is not left registered underneath
        $handler = $container->get(ErrorHandlerInterface::class);
        $bootstrapErrorHandler->unregister();
        $handler->register();

        // Deprecations raised before this point are recorded now, through the bound log
        $deprecations = $bootstrapErrorHandler->takeDeprecations();

        if ($deprecations !== []) {
            $container->get(BootDeprecationRecorder::class)->record($deprecations);
        }
    },
    // Application::shutdown() runs this (marko/testing does after every test that booted an
    // application). It pops exactly the handlers boot registered, from the same shared instance.
    'shutdown' => function (ErrorHandlerInterface $handler): void {
        $handler->unregister();
    },
];
