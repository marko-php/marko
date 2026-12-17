<?php

declare(strict_types=1);

namespace Marko\Testing;

use Closure;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Application;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Environment\AppEnvironment;
use Marko\Core\Exceptions\ArgumentConflictException;
use Marko\Core\Exceptions\ArgumentException;
use Marko\Core\Exceptions\BindingConflictException;
use Marko\Core\Exceptions\BindingException;
use Marko\Core\Exceptions\CircularDependencyException;
use Marko\Core\Exceptions\CommandException;
use Marko\Core\Exceptions\DiscoveryCacheException;
use Marko\Core\Exceptions\EventException;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Exceptions\PreferenceConflictException;
use Marko\Routing\Exceptions\RouteConflictException;
use Marko\Routing\Exceptions\RouteException;
use Marko\Testing\Config\OverridingConfigRepository;
use Psr\Container\ContainerExceptionInterface;
use ReflectionException;
use RuntimeException;
use Throwable;

/**
 * The one place marko/testing boots an application for a test.
 *
 * In a testing environment it gives a project that has no encryption key a fixed one, so a
 * fresh checkout runs its suite without hand setup. The keys are derived in code, never random
 * and never put in the environment: every worker and every run uses the same ones, and a boot
 * from the discovery cache does not see a changed environment variable.
 */
class TestApplication
{
    private const string DEFAULT_KEY_SEED = 'marko-testing-encryption-key';

    private const string SIGNING_KEY_SEED = 'marko-testing-url-signing-key';

    private const int DEFAULT_CIPHER_KEY_LENGTH = 32;

    /**
     * Boot the application at $basePath (the project root holding vendor/, app/ and config/) and
     * shut it down after the test (see {@see BootedApplications}).
     *
     * $configure runs in every environment, after the default keys and before any module boot
     * callback. It gets the container: wrap the config repository it finds there in another
     * OverridingConfigRepository to change more values. What it throws passes through.
     *
     * @param ?Closure(ContainerInterface): void $configure
     *
     * @throws ModuleException|CircularDependencyException|BindingConflictException|BindingException|PluginException|PreferenceConflictException|EventException|ContainerExceptionInterface|RouteException|RouteConflictException|CommandException|ReflectionException|RuntimeException|DiscoveryCacheException|ArgumentException|ArgumentConflictException|ConfigNotFoundException
     */
    public static function boot(
        string $basePath,
        ?Closure $configure = null,
    ): Application {
        if (!is_dir($basePath)) {
            throw new RuntimeException("Base path does not exist: $basePath");
        }

        $application = new Application(
            vendorPath: $basePath . '/vendor',
            modulesPath: $basePath . '/modules',
            appPath: $basePath . '/app',
        );
        BootedApplications::track($application);

        try {
            $application->initialize(
                configure: static function (ContainerInterface $container) use ($configure): void {
                    self::setDefaultKeys($container);

                    if ($configure !== null) {
                        $configure($container);
                    }
                },
            );
        } catch (Throwable $bootFailure) {
            self::shutDownAfterFailedBoot($application);

            throw $bootFailure;
        }

        return $application;
    }

    /**
     * Without this the bootstrap error handler of the failed boot stays installed for the next test.
     *
     * shutdown() can fail itself after a failed boot: a module's shutdown callback may need a
     * service the boot never got to bind, and then shutdown() stops before it removes the
     * bootstrap handler. The caller rethrows the boot failure, which is the error that explains
     * what went wrong, so the shutdown failure is dropped here.
     */
    private static function shutDownAfterFailedBoot(
        Application $application,
    ): void {
        try {
            $application->shutdown();
        } catch (Throwable) {
            // See above: the boot failure is the one that gets reported.
        } finally {
            $application->bootstrapErrorHandler->unregister();
        }
    }

    /**
     * @throws ContainerExceptionInterface|ConfigNotFoundException
     */
    private static function setDefaultKeys(
        ContainerInterface $container,
    ): void {
        if (!$container->get(AppEnvironment::class)->isTesting()) {
            return;
        }

        if (!$container->has(ConfigRepositoryInterface::class)) {
            return;
        }

        $config = $container->get(ConfigRepositoryInterface::class);
        $overrides = [];

        if (self::isEmpty($config, 'encryption.key')) {
            $overrides['encryption.key'] = self::encryptionKey($config);
        }

        if (self::isEmpty($config, 'routing.signing.key')) {
            $overrides['routing.signing.key'] = hash('sha256', self::SIGNING_KEY_SEED);
        }

        if ($overrides !== []) {
            $container->instance(
                ConfigRepositoryInterface::class,
                new OverridingConfigRepository($config, $overrides),
            );
        }
    }

    /**
     * @throws ConfigNotFoundException
     */
    private static function isEmpty(
        ConfigRepositoryInterface $config,
        string $key,
    ): bool {
        return $config->has($key)
            && in_array($config->get($key), ['', null], true);
    }

    /**
     * @throws ConfigNotFoundException
     */
    private static function encryptionKey(
        ConfigRepositoryInterface $config,
    ): string {
        $length = self::DEFAULT_CIPHER_KEY_LENGTH;

        if (
            function_exists('openssl_cipher_key_length')
            && $config->has('encryption.cipher')
        ) {
            $length = openssl_cipher_key_length($config->getString('encryption.cipher')) ?: $length;
        }

        return base64_encode(substr(hash('sha256', self::DEFAULT_KEY_SEED, true), 0, $length));
    }
}
