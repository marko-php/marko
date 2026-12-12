<?php

declare(strict_types=1);

use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    files: [
        ...packageAppModule('PackageApps\\Config\\'),
        'app/package-app/config/shop.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'host' => 'shop.example.com',
                'port' => 8080,
                'debug' => true,
                'tax_rate' => 0.2,
                'currencies' => ['EUR', 'USD'],
                'connection' => [
                    'charset' => 'utf8mb4',
                    'collation' => 'utf8mb4_unicode_ci',
                ],
            ];
            PHP,
        'config/shop.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'port' => 9000,
                'connection' => [
                    'collation' => 'utf8mb4_bin',
                ],
            ];
            PHP,
    ],
    use: function (Application $app): void {
        $config = $app->container->get(ConfigRepositoryInterface::class);

        expect($config->getInt('shop.port'))->toBe(9000)
            ->and($config->getString('shop.host'))->toBe('shop.example.com')
            ->and($config->getString('shop.connection.charset'))->toBe('utf8mb4')
            ->and($config->getString('shop.connection.collation'))->toBe('utf8mb4_bin')
            ->and($config->getBool('shop.debug'))->toBeTrue()
            ->and($config->getFloat('shop.tax_rate'))->toBe(0.2)
            ->and($config->getArray('shop.currencies'))->toBe(['EUR', 'USD'])
            ->and($config->get('shop.connection'))->toBe(['charset' => 'utf8mb4', 'collation' => 'utf8mb4_bin'])
            ->and($config->has('shop.missing'))->toBeFalse()
            ->and(fn () => $config->getString('shop.missing'))->toThrow(ConfigNotFoundException::class);
    },
);
