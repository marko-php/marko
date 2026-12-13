<?php

declare(strict_types=1);

namespace Marko\PageCache\Entity\Tests\Feature;

use CacheEntityPagePurge\Entity\Product;
use CacheEntityPagePurge\Repository\ProductRepository;
use Marko\Core\Application;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Testing\Http\TestClient;

/**
 * Build a project whose vendor/marko links the real packages a cached entity page needs, with
 * an in-memory SQLite database and an app/shop module: a Product entity, its repository, a tag
 * provider and one cacheable route.
 */
function entityPagePurgeProject(): string
{
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-entity-page-purge-' . bin2hex(random_bytes(6));
    $src = "$base/app/shop/src";

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$src/Entity", 0755, true);
    mkdir("$src/Repository", 0755, true);

    $packages = [
        'core',
        'config',
        'clock',
        'routing',
        'page-cache',
        'page-cache-file',
        'page-cache-entity',
        'database',
        'database-sqlite',
    ];

    foreach ($packages as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents("$base/config/database.php", <<<'PHP'
        <?php

        declare(strict_types=1);

        return [
            'driver' => 'sqlite',
            'database' => ':memory:',
        ];
        PHP);

    file_put_contents("$base/app/shop/composer.json", json_encode([
        'name' => 'app/shop',
        'autoload' => ['psr-4' => ['CacheEntityPagePurge\\' => 'src/']],
        'extra' => ['marko' => ['module' => true]],
    ]));

    file_put_contents("$src/Entity/Product.php", <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace CacheEntityPagePurge\Entity;

        use Marko\Database\Attributes\Column;
        use Marko\Database\Attributes\Table;
        use Marko\Database\Entity\Entity;
        use Marko\PageCache\Contracts\IdentityInterface;

        #[Table('products')]
        class Product extends Entity implements IdentityInterface
        {
            #[Column(primaryKey: true, autoIncrement: true)]
            public ?int $id = null;

            #[Column(length: 255)]
            public string $name = '';

            /**
             * @return list<string>
             */
            public function getIdentities(): array
            {
                return ["product-$this->id"];
            }
        }
        PHP);

    file_put_contents("$src/Repository/ProductRepository.php", <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace CacheEntityPagePurge\Repository;

        use CacheEntityPagePurge\Entity\Product;
        use Marko\Database\Repository\Repository;

        /**
         * @extends Repository<Product>
         */
        class ProductRepository extends Repository
        {
            protected const string ENTITY_CLASS = Product::class;
        }
        PHP);

    file_put_contents("$src/ProductTagProvider.php", <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace CacheEntityPagePurge;

        use Marko\PageCache\Attributes\Cacheable;
        use Marko\PageCache\Contracts\CacheTagProviderInterface;
        use Marko\Routing\Http\Request;

        class ProductTagProvider implements CacheTagProviderInterface
        {
            public function tags(
                Request $request,
                Cacheable $attribute,
            ): array {
                return ['product-' . basename($request->path())];
            }
        }
        PHP);

    file_put_contents("$src/ProductController.php", <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace CacheEntityPagePurge;

        use CacheEntityPagePurge\Repository\ProductRepository;
        use Marko\PageCache\Attributes\Cacheable;
        use Marko\Routing\Attributes\Get;
        use Marko\Routing\Http\Response;

        readonly class ProductController
        {
            public function __construct(
                private ProductRepository $productRepository,
            ) {}

            #[Get('/products/{id}')]
            #[Cacheable(ttlSeconds: 3600, provider: ProductTagProvider::class)]
            public function show(
                int $id,
            ): Response {
                return Response::html($this->productRepository->findOrFail($id)->name);
            }
        }
        PHP);

    return $base;
}

/**
 * Delete a project built by entityPagePurgeProject(). Symlinks are unlinked, never followed.
 */
function entityPagePurgeCleanup(
    string $path,
): void {
    if (
        is_link($path)
        || is_file($path)
    ) {
        unlink($path);

        return;
    }

    if (!is_dir($path)) {
        return;
    }

    foreach (scandir($path) ?: [] as $item) {
        if (
            $item !== '.'
            && $item !== '..'
        ) {
            entityPagePurgeCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('a cached entity page', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $_ENV['APP_ENV'] = 'production';
        $this->base = null;
        $this->app = null;
    });

    afterEach(function (): void {
        $this->app?->shutdown();

        foreach ($this->savedEnv as $key => [$env, $process]) {
            unset($_ENV[$key]);
            putenv($key);

            if ($env !== null) {
                $_ENV[$key] = $env;
            }

            if ($process !== false) {
                putenv("$key=$process");
            }
        }

        if ($this->base !== null) {
            entityPagePurgeCleanup($this->base);
        }
    });

    it(
        'serves the new page after an entity is saved when a tag provider returns the entity\'s tag',
        function (): void {
            $this->base = entityPagePurgeProject();
            $this->app = Application::boot($this->base);

            $this->app->container->get(ConnectionInterface::class)->execute(
                'CREATE TABLE products (id INTEGER PRIMARY KEY AUTOINCREMENT, name VARCHAR(255) NOT NULL)',
            );

            $products = $this->app->container->get(ProductRepository::class);

            foreach (['first old name', 'second old name'] as $name) {
                $product = new Product();
                $product->name = $name;
                $products->save($product);
            }

            $client = TestClient::forApplication($this->app);
            $client->get('/products/1');
            $client->get('/products/2');

            $this->app->container->get(ConnectionInterface::class)->execute(
                'UPDATE products SET name = ?',
                ['raw name'],
            );

            expect($client->get('/products/1')->body())->toBe('first old name')
                ->and($client->get('/products/2')->body())->toBe('second old name');

            /** @var Product $loaded */
            $loaded = $products->find(1);
            $loaded->name = 'new name';
            $products->save($loaded);

            expect($client->get('/products/1')->body())->toBe('new name')
                ->and($client->get('/products/2')->body())->toBe('second old name');
        },
    );
});
