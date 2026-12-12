<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Hashing\Contracts\HasherInterface;
use Marko\Hashing\Hash\BcryptHasher;
use Marko\Hashing\HashManager;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    env: ['BCRYPT_COST' => '4'],
    use: function (Application $app): void {
        $hashManager = $app->container->get(HashManager::class);
        $hash = $hashManager->hash('correct horse');

        expect($hash)->toStartWith('$2y$04$')
            ->not->toContain('correct horse')
            ->and($hashManager->verify('correct horse', $hash))->toBeTrue()
            ->and($hashManager->verify('wrong horse', $hash))->toBeFalse()
            ->and($hashManager->needsRehash($hash))->toBeFalse()
            ->and($app->container->get(HasherInterface::class))->toBeInstanceOf(BcryptHasher::class);
    },
);
