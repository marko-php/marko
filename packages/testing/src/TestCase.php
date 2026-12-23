<?php

declare(strict_types=1);

namespace Marko\Testing;

use Marko\Core\Exceptions\ArgumentException;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Exceptions\PluginException;
use PHPUnit\Framework\TestCase as PhpUnitTestCase;
use Throwable;

/**
 * Base test case for Marko applications.
 *
 * Registers PSR-4 autoloaders for app/* and modules/* before tests run so that
 * module classes resolve without per-project Composer classmap configuration.
 * No container or application boot is performed. After each test it shuts down
 * the applications the test booted through marko/testing (see BootedApplications).
 */
class TestCase extends PhpUnitTestCase
{
    /**
     * Set up autoloaders before each test.
     *
     * @throws ModuleException|ArgumentException|PluginException
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->registerModuleAutoloaders();
    }

    /**
     * Shut down every application this test booted through TestClient::boot() or
     * TestDatabase::boot(), so the test leaves PHP's error and exception handlers as it found them.
     *
     * @throws Throwable
     */
    protected function tearDown(): void
    {
        BootedApplications::shutdownAll();

        parent::tearDown();
    }

    /**
     * Register PSR-4 autoloaders for app/* and modules/* modules.
     *
     * Safe to call multiple times; registration is skipped for roots that were
     * already registered in this PHP process.
     *
     * @throws ModuleException|ArgumentException|PluginException
     */
    protected function registerModuleAutoloaders(): void
    {
        ModuleAutoloading::register($this->projectRoot());
    }

    /**
     * Locate the project root by walking up the directory tree from the current
     * working directory until a directory containing vendor/ is found.
     *
     * Returns the deepest ancestor (or the cwd itself) that contains vendor/.
     */
    protected function projectRoot(): string
    {
        return ModuleAutoloading::projectRoot();
    }
}
