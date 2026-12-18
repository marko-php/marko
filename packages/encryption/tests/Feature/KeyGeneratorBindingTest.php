<?php

declare(strict_types=1);

use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Container\BindingRegistry;
use Marko\Core\Container\Container;
use Marko\Core\Module\ModuleManifest;
use Marko\Encryption\Contracts\EncryptionKeyGeneratorInterface;
use Marko\Encryption\FallbackKeyGenerator;
use Marko\Encryption\OpenSsl\OpenSslKeyGenerator;
use Marko\Testing\Fake\FakeConfigRepository;

/**
 * Register the real module.php files of the given packages, in the given order.
 *
 * @param list<string> $packages Directory names under packages/
 */
function keyGeneratorContainer(
    array $packages,
): Container {
    $container = new Container();
    $container->instance(ConfigRepositoryInterface::class, new FakeConfigRepository([
        'encryption.key' => '',
        'encryption.cipher' => 'aes-256-gcm',
        'encryption.previous_keys' => [],
        'encryption.aad_fallback' => true,
    ]));

    $registry = new BindingRegistry($container);
    $modules = [];

    foreach ($packages as $package) {
        $module = require dirname(__DIR__, 3) . "/$package/module.php";
        $modules[] = new ModuleManifest(
            name: "marko/$package",
            version: '1.0.0',
            bindings: $module['bindings'] ?? [],
            source: 'vendor',
            fallbacks: $module['fallbacks'] ?? [],
        );
    }

    foreach ($modules as $module) {
        $registry->registerModule($module);
    }

    foreach ($modules as $module) {
        $registry->registerFallbacks($module);
    }

    return $container;
}

describe('key generator binding', function (): void {
    it('is used when no driver is installed', function (): void {
        $container = keyGeneratorContainer(['encryption']);

        expect($container->get(EncryptionKeyGeneratorInterface::class))->toBeInstanceOf(FallbackKeyGenerator::class);
    });

    it('gives way to the driver\'s generator in any load order', function (array $packages): void {
        $container = keyGeneratorContainer($packages);

        expect($container->get(EncryptionKeyGeneratorInterface::class))->toBeInstanceOf(OpenSslKeyGenerator::class);
    })->with([
        'driver first' => [['encryption-openssl', 'encryption']],
        'driver last' => [['encryption', 'encryption-openssl']],
    ]);
});
