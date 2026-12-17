<?php

declare(strict_types=1);

// This fixture is not a real Composer install: every marko/* package it needs
// is already autoloadable through the monorepo root's autoloader, so this file
// delegates to it.
//
// vendor/ -> console-app/ -> fixtures/ -> tests/ -> testing/ -> packages/ -> root
require dirname(__DIR__, 6) . '/vendor/autoload.php';
