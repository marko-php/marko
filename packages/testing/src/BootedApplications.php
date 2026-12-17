<?php

declare(strict_types=1);

namespace Marko\Testing;

use Closure;
use Marko\Core\Application;
use Throwable;

/**
 * The applications marko/testing booted during the current test.
 *
 * Booting runs every module's boot callback, and some of them change process-wide state: the
 * errors modules push a global error handler and exception handler. marko/testing owns the boot
 * (TestClient::boot(), TestDatabase::boot()), so it owns the teardown too: each booted application
 * is tracked here, and shutdownAll() calls Application::shutdown() on every one after the test,
 * which leaves PHP's handler stacks exactly as the test found them.
 *
 * It also holds the closures that undo a change to a shared application (TestDatabase::swap(),
 * TestClient::actingAs()): afterTest() registers one, and shutdownAll() runs them before it shuts
 * the applications down.
 *
 * shutdownAll() runs automatically: from TestCase::tearDown(), and for every Pest test (plain it()
 * tests included) through ShutdownApplicationsPlugin. Applications you boot yourself and wrap with
 * TestClient::forApplication() are yours to shut down.
 */
class BootedApplications
{
    /** @var array<int, Application> Keyed by object id, in boot order */
    private static array $applications = [];

    /** @var list<Closure(): void> In registration order */
    private static array $restores = [];

    public static function track(
        Application $application,
    ): void {
        self::$applications[spl_object_id($application)] = $application;
    }

    /**
     * Run $restore when the current test ends, before the applications are shut down.
     *
     * @param Closure(): void $restore
     */
    public static function afterTest(
        Closure $restore,
    ): void {
        self::$restores[] = $restore;
    }

    /**
     * Shut down every tracked application, the most recently booted first (handlers come off
     * PHP's stacks in the reverse order they went on), and forget them.
     *
     * The after-test closures run first, the newest first, so a module's shutdown callback gets
     * the real services back. Every closure runs and every application is shut down even when
     * one throws; the first failure is rethrown after.
     *
     * @throws Throwable
     */
    public static function shutdownAll(): void
    {
        $restores = array_reverse(self::$restores);
        self::$restores = [];
        $failure = null;

        foreach ($restores as $restore) {
            try {
                $restore();
            } catch (Throwable $throwable) {
                $failure ??= $throwable;
            }
        }

        $applications = array_reverse(self::$applications);
        self::$applications = [];

        foreach ($applications as $application) {
            try {
                $application->shutdown();
            } catch (Throwable $throwable) {
                $failure ??= $throwable;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }
}
