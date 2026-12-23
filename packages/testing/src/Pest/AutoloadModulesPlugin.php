<?php

declare(strict_types=1);

namespace Marko\Testing\Pest;

use Marko\Core\Exceptions\ArgumentException;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Exceptions\PluginException;
use Marko\Testing\ModuleAutoloading;
use Pest\Contracts\Plugins\Bootable;

/**
 * Registers the autoloaders of app/ and modules/ when Pest boots, so their classes load in
 * the file-level code and datasets of test files, before any TestCase::setUp().
 *
 * Declared in composer.json under extra.pest.plugins. Pest boots it in the main
 * process and in every --parallel worker, after it loaded tests/Pest.php and its other
 * setup files; ModuleAutoloading says what to do for those.
 */
class AutoloadModulesPlugin implements Bootable
{
    /**
     * @throws ModuleException|ArgumentException|PluginException
     */
    public function boot(): void
    {
        ModuleAutoloading::register();
    }
}
