<?php

declare(strict_types=1);

namespace Marko\Authentication\Exceptions;

use Marko\Authentication\Contracts\RememberTokenStorageInterface;
use Marko\Authentication\Contracts\ResetLinkNotifierInterface;
use Marko\Authentication\Contracts\UserPersisterInterface;
use Marko\Authentication\Contracts\UserProviderInterface;
use Marko\Authentication\Contracts\VerificationNotifierInterface;
use Marko\Core\Exceptions\MarkoException;

class NoDriverException extends MarkoException
{
    /**
     * Interfaces no driver package provides: the app implements and binds them.
     *
     * @var array<int, class-string>
     */
    private const array APP_PROVIDED_INTERFACES = [
        UserProviderInterface::class,
        UserPersisterInterface::class,
        ResetLinkNotifierInterface::class,
        VerificationNotifierInterface::class,
    ];

    public static function noDriverInstalled(
        ?string $interface = null,
    ): self {
        if ($interface !== null) {
            return self::unboundInterface($interface);
        }

        $drivers = require __DIR__ . '/../../known-drivers.php';
        $packageList = self::formatDriverList($drivers);

        return new self(
            message: 'No authentication driver installed.',
            context: 'Attempted to resolve an authentication interface but no implementation is bound.',
            suggestion: "Install an authentication driver:\n$packageList",
        );
    }

    private static function unboundInterface(
        string $interface,
    ): self {
        $shortName = substr($interface, (int) strrpos($interface, '\\') + 1);
        $message = "$interface has no binding.";
        $suggestion = "Bind an implementation of $shortName under 'bindings' in your module.php";

        if (in_array($interface, self::APP_PROVIDED_INTERFACES, true)) {
            $implementation = 'Your' . substr($shortName, 0, -strlen('Interface'));
            $message .= ' The application must provide it.';
            $suggestion = "Implement $shortName and bind your class under 'bindings' in your module.php, for example $shortName::class => $implementation::class";
        }

        if ($interface === UserProviderInterface::class) {
            $suggestion .= ". A provider can also be named with the 'class' key of its entry in authentication.providers.";
        }

        if ($interface === RememberTokenStorageInterface::class) {
            $suggestion = "Install the database storage: composer require marko/authentication-database, then run marko db:migrate. Or bind your own implementation of $shortName under 'bindings' in your module.php";
        }

        return new self(
            message: $message,
            context: "Attempted to resolve $interface but no implementation is bound.",
            suggestion: $suggestion,
        );
    }

    /**
     * @param array<string, string> $drivers
     */
    private static function formatDriverList(
        array $drivers,
    ): string {
        $lines = [];
        foreach ($drivers as $package => $description) {
            $docsUrl = self::docsUrl($package);
            $lines[] = "- $package: $description";
            $lines[] = "  Install: composer require $package";
            $lines[] = "  Docs: $docsUrl";
        }

        return implode("\n", $lines);
    }

    private static function docsUrl(
        string $package,
    ): string {
        $basename = substr($package, strlen('marko/'));

        return "https://marko.build/docs/packages/$basename/";
    }
}
