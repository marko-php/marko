<?php

declare(strict_types=1);

use Marko\Tests\PackageApps\PackageApp;

require_once __DIR__ . '/support.php';

pest()->group('package-apps');

it('uses :dataset in a real app with its companions', function (string $name): void {
    $case = loadPackageCase($name);

    requirePackageExtension($name, $case);

    PackageApp::uses($name, $case);
})->with(packageCaseNames());
