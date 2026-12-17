<?php

declare(strict_types=1);

use Marko\Errors\Contracts\ErrorHandlerInterface;
use Marko\ErrorsAdvanced\AdvancedErrorHandler;

// Marko-specific configuration for this module.
// Name and version come from composer.json.

// This package binds ErrorHandlerInterface to its handler, replacing the fallback of marko/errors-simple.
// marko/errors-simple still registers the handler at boot and unregisters it at shutdown.
return [
    'bindings' => [
        ErrorHandlerInterface::class => AdvancedErrorHandler::class,
    ],
    'arguments' => [
        // The optional FormatterInterface must stay null, not be autowired. The clock and the
        // environment autowire: Environment picks up the application's AppEnvironment, so any
        // non-development environment (including an unset one) renders the safe generic page.
        AdvancedErrorHandler::class => [
            'prettyHtmlFormatter' => null,
        ],
    ],
];
