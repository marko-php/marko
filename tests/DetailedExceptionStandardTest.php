<?php

declare(strict_types=1);

use Marko\Core\Exceptions\DetailedExceptionInterface;
use Marko\Tests\Support\UnsupportedFeature\UnsupportedFeatureDetector;
use Marko\Tests\Support\UnsupportedFeature\UnsupportedFeatureDiscovery;

require_once __DIR__ . '/Support/UnsupportedFeature/UnsupportedFeatureDetector.php';
require_once __DIR__ . '/Support/UnsupportedFeature/UnsupportedFeatureDiscovery.php';

/** Classes that cannot name the interface. Each needs a reason. */
const DETAILED_EXCEPTION_EXCEPTIONS = [
    // marko/env does not require marko/core, which declares the interface.
    'Marko\Env\Exceptions\EnvException',
];

it(
    'finds no exception with a context and a suggestion that does not implement DetailedExceptionInterface',
    function (): void {
        $files = new UnsupportedFeatureDiscovery()->discover(dirname(__DIR__) . '/packages');
        $classes = array_keys(new UnsupportedFeatureDetector()->declaredClasses($files));

        // A class that cannot be loaded cannot be checked, so it fails here rather than being skipped.
        $violations = array_filter(
            $classes,
            fn (string $class): bool => !class_exists($class)
                || (
                    is_a($class, Throwable::class, true)
                    && !is_a($class, DetailedExceptionInterface::class, true)
                    && method_exists($class, 'getContext')
                    && method_exists($class, 'getSuggestion')
                ),
        );

        expect($classes)->not->toBeEmpty()
            ->and(implode("\n", array_diff($violations, DETAILED_EXCEPTION_EXCEPTIONS)))->toBe('');
    },
);
