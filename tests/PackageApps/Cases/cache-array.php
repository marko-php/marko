<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;
use PackageApps\CacheArray\GreetingReader;
use PackageApps\CacheArray\GreetingWriter;

return new PackageCase(
    files: [
        ...packageAppModule('PackageApps\\CacheArray\\'),
        'app/package-app/src/GreetingWriter.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\CacheArray;

            use Marko\Cache\Contracts\CacheInterface;

            readonly class GreetingWriter
            {
                public function __construct(
                    private CacheInterface $cache,
                ) {}

                public function remember(
                    string $name,
                ): void {
                    $this->cache->set('greeting', "Hello, $name");
                }
            }
            PHP,
        'app/package-app/src/GreetingReader.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\CacheArray;

            use Marko\Cache\Contracts\CacheInterface;

            readonly class GreetingReader
            {
                public function __construct(
                    private CacheInterface $cache,
                ) {}

                public function recall(): ?string
                {
                    return $this->cache->get('greeting');
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $app->container->get(GreetingWriter::class)->remember('Marko');

        expect($app->container->get(GreetingReader::class)->recall())->toBe('Hello, Marko');
    },
);
