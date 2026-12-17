<?php

declare(strict_types=1);

use Marko\Testing\ModuleAutoloading;

use function Marko\Testing\Tests\newTemporaryDirectory;
use function Marko\Testing\Tests\removeTemporaryDirectories;

afterAll(function (): void {
    removeTemporaryDirectories();
});

it('registers the autoloaders of app and modules below a project root', function (): void {
    $root = dirname(__DIR__) . '/fixtures/autoload-project';

    ModuleAutoloading::register($root);

    expect(class_exists('AutoloadFixture\Shop\ShopItem'))->toBeTrue()
        ->and(class_exists('AutoloadFixture\Catalog\CatalogItem'))->toBeTrue();
});

it('registers a project root once', function (): void {
    $root = newTemporaryDirectory();
    mkdir("$root/app/once", 0755, true);
    file_put_contents("$root/app/once/composer.json", json_encode([
        'name' => 'app/once',
        'extra' => ['marko' => ['module' => true]],
        'autoload' => ['psr-4' => ['AutoloadOnce\\' => 'src/']],
    ]));

    ModuleAutoloading::register($root);
    $afterFirst = count(spl_autoload_functions());

    ModuleAutoloading::register($root);

    expect(count(spl_autoload_functions()))->toBe($afterFirst);
});
