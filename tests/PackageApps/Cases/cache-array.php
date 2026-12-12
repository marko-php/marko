<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;
use PackageApps\CacheArray\Greeter;

return new PackageCase(
    files: [
        ...packageAppModule('PackageApps\\CacheArray\\'),
        'app/package-app/src/Greeter.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\CacheArray;

            use Marko\Cache\Contracts\CacheInterface;

            readonly class Greeter
            {
                public function __construct(
                    private CacheInterface $cache,
                ) {}

                public function remember(
                    string $name,
                ): void {
                    $this->cache->set('greeting', "Hello, $name");
                }

                public function recall(): ?string
                {
                    return $this->cache->get('greeting');
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $greeter = $app->container->get(Greeter::class);

        $greeter->remember('Marko');

        expect($greeter->recall())->toBe('Hello, Marko');
    },
);
