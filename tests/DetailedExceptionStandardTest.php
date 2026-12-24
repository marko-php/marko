<?php

declare(strict_types=1);

use Marko\Core\Exceptions\DetailedExceptionInterface;
use Marko\Core\Exceptions\MarkoException;
use Marko\Env\Exceptions\EnvException;
use Marko\Tests\Support\UnsupportedFeature\UnsupportedFeatureDetector;
use Marko\Tests\Support\UnsupportedFeature\UnsupportedFeatureDiscovery;

require_once __DIR__ . '/Support/UnsupportedFeature/UnsupportedFeatureDetector.php';
require_once __DIR__ . '/Support/UnsupportedFeature/UnsupportedFeatureDiscovery.php';

/** Classes that cannot name the interface. Each needs a reason, and an entry that stops applying fails. */
const DETAILED_EXCEPTION_EXCEPTIONS = [
    // marko/env does not require marko/core, which declares the interface.
    'Marko\Env\Exceptions\EnvException',
];

/**
 * Returns a line for every class that breaks the standard and is not on the allowlist, and for every
 * allowlist entry that no class breaks the standard for.
 *
 * @param array<string> $classes
 * @param array<string> $allowlist
 *
 * @return list<string>
 */
function detailedExceptionFailures(
    array $classes,
    array $allowlist,
): array {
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

    $stale = array_map(
        fn (string $entry): string => "$entry is on the allowlist but implements the interface or no longer exists",
        array_diff($allowlist, $violations),
    );

    return [...array_diff($violations, $allowlist), ...$stale];
}

it(
    'finds no exception with a context and a suggestion that does not implement DetailedExceptionInterface',
    function (): void {
        $files = new UnsupportedFeatureDiscovery()->discover(dirname(__DIR__) . '/packages');
        $classes = array_keys(new UnsupportedFeatureDetector()->declaredClasses($files));

        expect($classes)->not->toBeEmpty()
            ->and(implode("\n", detailedExceptionFailures($classes, DETAILED_EXCEPTION_EXCEPTIONS)))->toBe('');
    },
);

it(
    'fails on an allowlisted exception that implements DetailedExceptionInterface or no longer exists',
    function (): void {
        $failures = detailedExceptionFailures(
            [MarkoException::class, EnvException::class],
            [EnvException::class, MarkoException::class, 'Marko\Gone\GoneException'],
        );

        expect($failures)->toHaveCount(2)
            ->and($failures[0])->toContain(MarkoException::class)->toContain('allowlist')
            ->and($failures[1])->toContain('Marko\Gone\GoneException')->toContain('allowlist');
    },
);
