<?php

declare(strict_types=1);

use Marko\ErrorsAdvanced\AdvancedErrorHandler;

// Marko-specific configuration for this module.
// Name and version come from composer.json.

// marko/errors-simple binds ErrorHandlerInterface to this package's handler when this package is
// installed, and registers it at boot and unregisters it at shutdown.
return [
    'arguments' => [
        // The optional FormatterInterface must stay null, not be autowired. The clock and the
        // environment autowire: Environment picks up the application's AppEnvironment, so any
        // non-development environment (including an unset one) renders the safe generic page.
        AdvancedErrorHandler::class => [
            'prettyHtmlFormatter' => null,
        ],
    ],
];
