<?php

declare(strict_types=1);

namespace Marko\Testing\Pest;

use Marko\Core\Exceptions\ModuleException;
use Marko\Testing\ModuleAutoloading;
use Pest\Contracts\Plugins\Bootable;

/**
 * Registers the autoloaders of app/ and modules/ when Pest boots, so their classes load in
 * the file-level code and datasets of test files, before any TestCase::setUp().
 *
 * Declared in composer.json under extra.pest.plugins. Pest boots it after tests/Pest.php,
 * Helpers.php and Datasets/ are loaded, in the main process and in every --parallel worker.
 * For those files call ModuleAutoloading::register() at the top of tests/Pest.php.
 */
class AutoloadModulesPlugin implements Bootable
{
    /**
     * @throws ModuleException
     */
    public function boot(): void
    {
        ModuleAutoloading::register();
    }
}
