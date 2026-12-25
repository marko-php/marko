<?php

declare(strict_types=1);

// Loads the API checker's own classes. There is no autoload-dev entry on purpose: a stale autoloader would break it.
spl_autoload_register(function (string $class): void {
    $prefix = 'Marko\\Tools\\ApiCheck\\';

    if (str_starts_with($class, $prefix)) {
        require_once __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});
