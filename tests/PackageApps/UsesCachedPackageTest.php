<?php

declare(strict_types=1);

use Marko\Tests\PackageApps\PackageApp;

require_once __DIR__ . '/support.php';

pest()->group('package-apps');

it('uses :dataset from the discovery cache', function (string $name): void {
    $case = loadPackageCase($name);

    requirePackageExtension($name, $case);

    PackageApp::usesFromCache($name, $case);
})->with(packageCaseNames());
