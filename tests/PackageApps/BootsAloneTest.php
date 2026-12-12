<?php

declare(strict_types=1);

use Marko\Tests\PackageApps\PackageApp;

require_once __DIR__ . '/support.php';

pest()->group('package-apps');

it('boots :dataset with only its composer requirements', function (string $name): void {
    PackageApp::bootsAlone($name, loadPackageCase($name));
})->with(packageCaseNames());
