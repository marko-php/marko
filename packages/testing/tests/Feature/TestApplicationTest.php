<?php

declare(strict_types=1);

use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Container\ContainerInterface;
use Marko\Encryption\Contracts\EncryptorInterface;
use Marko\Routing\RoutingConfig;
use Marko\Routing\Signing\HmacUrlSigner;
use Marko\Testing\BootedApplications;
use Marko\Testing\Config\OverridingConfigRepository;
use Marko\Testing\TestApplication;

use function Marko\Testing\Tests\failingShutdownAppPath;
use function Marko\Testing\Tests\globalHandlerStacks;
use function Marko\Testing\Tests\keysAppPath;
use function Marko\Testing\Tests\withAppEnv;
use function Marko\Testing\Tests\withEnvVariables;

describe('TestApplication', function (): void {
    afterEach(function (): void {
        BootedApplications::shutdownAll();
    });

    it('boots with a working encryption key when the testing environment has none', function (): void {
        $application = withAppEnv('testing', fn () => withEnvVariables(
            ['ENCRYPTION_KEY' => null, 'URL_SIGNING_KEY' => null],
            fn () => TestApplication::boot(keysAppPath()),
        ));

        $encryptor = $application->container->get(EncryptorInterface::class);

        expect($encryptor->decrypt($encryptor->encrypt('secret')))->toBe('secret');
    });

    it('boots with a working url signing key when the testing environment has none', function (): void {
        $application = withAppEnv('testing', fn () => withEnvVariables(
            ['ENCRYPTION_KEY' => null, 'URL_SIGNING_KEY' => null],
            fn () => TestApplication::boot(keysAppPath()),
        ));

        $key = $application->container->get(RoutingConfig::class)->signingKey();

        expect(strlen($key))->toBeGreaterThanOrEqual(HmacUrlSigner::MIN_KEY_LENGTH);
    });

    it('sets no default keys outside a testing environment', function (): void {
        $application = withAppEnv('production', fn () => withEnvVariables(
            ['ENCRYPTION_KEY' => null, 'URL_SIGNING_KEY' => null],
            fn () => TestApplication::boot(keysAppPath()),
        ));

        $config = $application->container->get(ConfigRepositoryInterface::class);

        expect($config->get('encryption.key'))->toBe('')
            ->and($config->get('routing.signing.key'))->toBe('');
    });

    it('runs the configure closure of the caller outside a testing environment too', function (): void {
        $calls = new stdClass();
        $calls->count = 0;

        $application = withAppEnv('production', fn () => withEnvVariables(
            ['ENCRYPTION_KEY' => null, 'URL_SIGNING_KEY' => null],
            fn () => TestApplication::boot(
                keysAppPath(),
                function (ContainerInterface $container) use ($calls): void {
                    $calls->count++;
                    $container->instance(
                        ConfigRepositoryInterface::class,
                        new OverridingConfigRepository(
                            $container->get(ConfigRepositoryInterface::class),
                            ['encryption.cipher' => 'aes-128-gcm'],
                        ),
                    );
                },
            ),
        ));

        expect($calls->count)->toBe(1)
            ->and($application->container->get(ConfigRepositoryInterface::class)->get('encryption.cipher'))
            ->toBe('aes-128-gcm');
    });

    it('leaves no error handler behind when boot fails', function (): void {
        $before = globalHandlerStacks();
        $failure = new RuntimeException('configure failed');

        expect(fn () => TestApplication::boot(
            keysAppPath(),
            function () use ($failure): void {
                throw $failure;
            },
        ))->toThrow(fn (RuntimeException $thrown) => expect($thrown)->toBe($failure))
            ->and(globalHandlerStacks())->toBe($before);
    });

    it('rethrows the boot failure when shutting down fails too', function (): void {
        $before = globalHandlerStacks();
        $failure = new RuntimeException('configure failed');

        expect(fn () => TestApplication::boot(
            failingShutdownAppPath(),
            function () use ($failure): void {
                throw $failure;
            },
        ))->toThrow(fn (RuntimeException $thrown) => expect($thrown)->toBe($failure))
            ->and(globalHandlerStacks())->toBe($before);
    });

    it('keeps the keys the project configures', function (): void {
        $encryptionKey = base64_encode(str_repeat('k', 32));
        $signingKey = str_repeat('s', 40);

        $application = withAppEnv('testing', fn () => withEnvVariables(
            ['ENCRYPTION_KEY' => $encryptionKey, 'URL_SIGNING_KEY' => $signingKey],
            fn () => TestApplication::boot(keysAppPath()),
        ));

        $config = $application->container->get(ConfigRepositoryInterface::class);

        expect($config->get('encryption.key'))->toBe($encryptionKey)
            ->and($application->container->get(RoutingConfig::class)->signingKey())->toBe($signingKey);
    });
});
