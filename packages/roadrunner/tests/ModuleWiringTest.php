<?php

declare(strict_types=1);

namespace Marko\Roadrunner\Tests;

use Marko\Core\Container\BindingRegistry;
use Marko\Core\Container\Container;
use Marko\Core\Module\ModuleManifest;
use Marko\Core\Upload\UploadedPathRegistry;

describe('roadrunner module.php', function (): void {
    it('shares one uploaded path registry across resolutions when the roadrunner module is loaded', function (): void {
        $moduleConfig = require dirname(__DIR__) . '/module.php';
        $container = new Container();

        (new BindingRegistry($container))->registerModule(new ModuleManifest(
            name: 'marko/roadrunner',
            version: 'dev',
            bindings: $moduleConfig['bindings'],
            singletons: $moduleConfig['singletons'],
        ));

        expect($container->get(UploadedPathRegistry::class))
            ->toBeInstanceOf(UploadedPathRegistry::class)
            ->toBe($container->get(UploadedPathRegistry::class));
    });
});
