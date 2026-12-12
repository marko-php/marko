<?php

declare(strict_types=1);

use Marko\Core\Container\ContainerInterface;
use Marko\Core\Error\BootstrapErrorHandler;
use Marko\Core\Module\ModuleManifest;
use Marko\Core\Module\ModuleRepositoryInterface;
use Marko\Errors\Contracts\ErrorHandlerInterface;
use Marko\ErrorsAdvanced\AdvancedErrorHandler;
use Marko\ErrorsSimple\SimpleErrorHandler;

// Marko-specific configuration for this module.
// Name and version come from composer.json.

return [
    'bindings' => [
        // marko/errors-advanced requires this package. Its handler is chosen here, not bound in its own
        // module.php, because two vendor modules binding one interface is a binding conflict. An app
        // module binding the interface still overrides both.
        ErrorHandlerInterface::class => function (ContainerInterface $container): ErrorHandlerInterface {
            $advancedInstalled = array_any(
                $container->get(ModuleRepositoryInterface::class)->all(),
                fn (ModuleManifest $module): bool => $module->name === 'marko/errors-advanced',
            );

            return $container->get($advancedInstalled ? AdvancedErrorHandler::class : SimpleErrorHandler::class);
        },
    ],
    // Shared, so the shutdown callback unregisters the instance boot registered
    'singletons' => [
        ErrorHandlerInterface::class,
    ],
    'boot' => function (ContainerInterface $container, BootstrapErrorHandler $bootstrapErrorHandler) {
        // Get the error handler and register it in place of core's bootstrap
        // handler, so the bootstrap handler is not left registered underneath
        $handler = $container->get(ErrorHandlerInterface::class);
        $bootstrapErrorHandler->unregister();
        $handler->register();
    },
    // Application::shutdown() runs this (marko/testing does after every test that booted an
    // application). It pops exactly the handlers boot registered, from the same shared instance.
    'shutdown' => function (ErrorHandlerInterface $handler): void {
        $handler->unregister();
    },
];
