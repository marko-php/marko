<?php

declare(strict_types=1);

use Marko\Authentication\Contracts\GuardInterface;
use Marko\Authentication\Contracts\RememberTokenStorageInterface;
use Marko\Authentication\Contracts\ResetLinkNotifierInterface;
use Marko\Authentication\Contracts\UserPersisterInterface;
use Marko\Authentication\Contracts\UserProviderInterface;
use Marko\Authentication\Contracts\VerificationNotifierInterface;
use Marko\Authentication\Exceptions\NoDriverException;
use Marko\Core\Exceptions\MarkoException;

describe('NoDriverException', function (): void {
    it('authentication NoDriverException reads from known-drivers.php and includes docs URL', function (): void {
        $knownDrivers = require __DIR__ . '/../../known-drivers.php';
        $exception = NoDriverException::noDriverInstalled();

        foreach ($knownDrivers as $package => $description) {
            $basename = substr($package, strlen('marko/'));
            expect($exception->getSuggestion())
                ->toContain($package)
                ->and($exception->getSuggestion())->toContain($description)
                ->and($exception->getSuggestion())->toContain("composer require $package")
                ->and($exception->getSuggestion())->toContain("https://marko.build/docs/packages/$basename/");
        }
    });

    it('no longer exposes a DRIVER_PACKAGES const', function (): void {
        $reflection = new ReflectionClass(NoDriverException::class);
        $constant = $reflection->getReflectionConstant('DRIVER_PACKAGES');

        expect($constant)->toBeFalse();
    });

    it('includes context about resolving authentication interfaces', function (): void {
        $exception = NoDriverException::noDriverInstalled();

        expect($exception->getContext())->toContain('authentication interface');
    });

    it('extends MarkoException', function (): void {
        $exception = NoDriverException::noDriverInstalled();

        expect($exception)->toBeInstanceOf(MarkoException::class);
    });

    it('names the user provider interface and suggests binding it in module.php', function (): void {
        $exception = NoDriverException::noDriverInstalled(UserProviderInterface::class);

        expect($exception->getMessage())
            ->toContain(UserProviderInterface::class)
            ->toContain('no binding')
            ->toContain('must provide')
            ->and($exception->getSuggestion())
            ->toContain('module.php')
            ->toContain('bindings')
            ->toContain('UserProviderInterface::class => YourUserProvider::class')
            ->toContain('authentication.providers')
            ->toContain("'class'");
    });

    it('does not suggest marko/authentication-token for a missing user provider', function (): void {
        $exception = NoDriverException::noDriverInstalled(UserProviderInterface::class);

        expect($exception->getMessage())->not->toContain('marko/authentication-token')
            ->and($exception->getContext())->not->toContain('marko/authentication-token')
            ->and($exception->getSuggestion())->not->toContain('marko/authentication-token');
    });

    it('names the reset link and verification notifier interfaces when they are unbound', function (
        string $interface,
    ): void {
        $exception = NoDriverException::noDriverInstalled($interface);
        $shortName = substr($interface, strrpos($interface, '\\') + 1);

        expect($exception->getMessage())
            ->toContain($interface)
            ->toContain('no binding')
            ->toContain('must provide')
            ->and($exception->getSuggestion())
            ->toContain("$shortName::class =>")
            ->toContain('module.php')
            ->not->toContain('UserProviderInterface')
            ->not->toContain('authentication.providers')
            ->not->toContain('marko/authentication-token')
            ->and($exception->getContext())->not->toContain('marko/authentication-token');
    })->with([
        'user persister' => [UserPersisterInterface::class],
        'reset link notifier' => [ResetLinkNotifierInterface::class],
        'verification notifier' => [VerificationNotifierInterface::class],
    ]);

    it('suggests marko/authentication-database when no remember token storage is bound', function (): void {
        $exception = NoDriverException::noDriverInstalled(RememberTokenStorageInterface::class);

        expect($exception->getMessage())
            ->toContain(RememberTokenStorageInterface::class)
            ->toContain('no binding')
            ->and($exception->getSuggestion())
            ->toContain('composer require marko/authentication-database')
            ->toContain('marko db:migrate')
            ->toContain('module.php')
            ->toContain('bind your own implementation of RememberTokenStorageInterface');
    });

    it('names any other interface and says it has no binding', function (): void {
        $exception = NoDriverException::noDriverInstalled(GuardInterface::class);

        expect($exception->getMessage())
            ->toContain(GuardInterface::class)
            ->toContain('no binding')
            ->not->toContain('must provide')
            ->and($exception->getSuggestion())
            ->toContain('module.php')
            ->toContain('bindings')
            ->not->toContain('marko/authentication-token')
            ->not->toContain('composer require')
            ->and($exception->getMessage())->not->toContain('marko/authentication-token')
            ->and($exception->getContext())->not->toContain('marko/authentication-token');
    });

    it('still lists the known drivers when no interface is given', function (): void {
        $exception = NoDriverException::noDriverInstalled();

        expect($exception->getMessage())->toBe('No authentication driver installed.')
            ->and($exception->getSuggestion())
            ->toContain('Install an authentication driver:')
            ->toContain('composer require marko/authentication-token');
    });
});
