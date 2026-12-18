<?php

declare(strict_types=1);

// PHPStan does not expand `*` in `paths`, so this file finds the src directory of every package.
// A new package is analysed from its first pull request, with no entry to remember.
return [
    'parameters' => [
        'paths' => glob(__DIR__ . '/packages/*/src', GLOB_ONLYDIR),
    ],
];
