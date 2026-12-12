<?php

declare(strict_types=1);

namespace Marko\Cache\Memory\Tests\Feature\Wiring;

use Marko\Cache\Contracts\CacheInterface;
use Marko\Core\Application;
use Marko\Testing\Http\TestClient;

readonly class CacheWriter
{
    public function __construct(
        private CacheInterface $cache,
    ) {}

    public function store(
        string $value,
    ): void {
        $this->cache->set('shared', $value);
    }
}

readonly class CacheReader
{
    public function __construct(
        private CacheInterface $cache,
    ) {}

    public function read(): mixed
    {
        return $this->cache->get('shared');
    }
}

/**
 * Build a project that links the real cache packages, with an app module that binds
 * nothing and holds a controller storing and returning a cached value.
 */
function arrayCacheProject(): string
{
    $base = createIntegrationProject(['core', 'config', 'clock', 'routing', 'cache', 'cache-array']);
    $namespace = 'ArrayCacheWiring' . bin2hex(random_bytes(6));

    makeIntegrationDirectory("$base/config");
    makeIntegrationDirectory("$base/app/shop/src");

    file_put_contents(
        "$base/app/shop/composer.json",
        json_encode([
            'name' => 'app/shop',
            'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ], JSON_THROW_ON_ERROR),
    );

    file_put_contents(
        "$base/app/shop/module.php",
        <<<'PHP'
            <?php

            declare(strict_types=1);

            return [];
            PHP,
    );

    file_put_contents(
        "$base/app/shop/src/NoteController.php",
        <<<PHP
            <?php

            declare(strict_types=1);

            namespace $namespace;

            use Marko\\Cache\\Contracts\\CacheInterface;
            use Marko\\Routing\\Attributes\\Get;
            use Marko\\Routing\\Attributes\\Post;
            use Marko\\Routing\\Http\\Response;

            readonly class NoteController
            {
                public function __construct(
                    private CacheInterface \$cache,
                ) {}

                #[Post('/note')]
                public function store(): Response
                {
                    \$this->cache->set('note', 'remembered');

                    return new Response('stored');
                }

                #[Get('/note')]
                public function show(): Response
                {
                    return new Response(\$this->cache->get('note') ?? 'nothing cached');
                }
            }
            PHP,
    );

    return $base;
}

describe('the array cache wiring', function (): void {
    beforeEach(function (): void {
        $this->base = arrayCacheProject();
        $this->app = Application::boot($this->base);
    });

    afterEach(function (): void {
        $this->app->shutdown();
        removeIntegrationProject($this->base);
    });

    it('shares cached values between services', function (): void {
        $this->app->container->get(CacheWriter::class)->store('hello');

        expect($this->app->container->get(CacheReader::class)->read())->toBe('hello');
    });

    it('keeps cached values between requests of one application', function (): void {
        $client = TestClient::forApplication($this->app);

        $client->post('/note');

        $client->get('/note')->assertSee('remembered');
    });
});
