<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Testing\Http\TestClient;
use Marko\Tests\PackageApps\PackageCase;
use PackageApps\PageCacheEntity\Entity\Product;
use PackageApps\PageCacheEntity\Repository\ProductRepository;

return new PackageCase(
    with: ['page-cache-file', 'database-sqlite'],
    files: [
        'config/database.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'driver' => 'sqlite',
                'database' => 'storage/database.sqlite',
            ];
            PHP,
        ...packageAppModule('PackageApps\\PageCacheEntity\\'),
        'app/package-app/src/Entity/Product.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\PageCacheEntity\Entity;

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
            PHP,
        'app/package-app/src/Repository/ProductRepository.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\PageCacheEntity\Repository;

            use Marko\Database\Repository\Repository;
            use PackageApps\PageCacheEntity\Entity\Product;

            /**
             * @extends Repository<Product>
             */
            class ProductRepository extends Repository
            {
                protected const string ENTITY_CLASS = Product::class;
            }
            PHP,
        'app/package-app/src/ProductController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\PageCacheEntity;

            use Marko\PageCache\Attributes\Cacheable;
            use Marko\Routing\Attributes\Get;
            use Marko\Routing\Http\Response;
            use PackageApps\PageCacheEntity\Repository\ProductRepository;

            readonly class ProductController
            {
                public function __construct(
                    private ProductRepository $productRepository,
                ) {}

                // The tag is fixed: placeholders in tags are not replaced.
                #[Get('/product')]
                #[Cacheable(ttlSeconds: 60, tags: ['product-1'])]
                public function show(): Response
                {
                    $file = getcwd() . '/storage/product-renders.txt';
                    $renders = is_file($file) ? (int) file_get_contents($file) : 0;
                    $renders++;
                    file_put_contents($file, (string) $renders);

                    return new Response($this->productRepository->findOrFail(1)->name . " (render $renders)");
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        migratePackageApp($app);

        $products = $app->container->get(ProductRepository::class);
        $connection = $app->container->get(ConnectionInterface::class);
        $client = TestClient::forApplication($app);

        $product = new Product();
        $product->name = 'Old name';
        $products->save($product);

        $first = $client->get('/product');
        $second = $client->get('/product');

        // A write behind the repository's back purges nothing: the page stays cached.
        $connection->execute('UPDATE products SET name = ? WHERE id = ?', ['Raw name', $product->id]);
        $stale = $client->get('/product');

        expect($product->getIdentities())->toBe(['product-1'])
            ->and($first->body())->toBe('Old name (render 1)')
            ->and($second->body())->toBe('Old name (render 1)')
            ->and($stale->body())->toBe('Old name (render 1)');

        // Saving through the repository raises EntityUpdated, which purges the tag.
        $loaded = $products->find($product->id);
        $loaded->name = 'New name';
        $products->save($loaded);

        $fresh = $client->get('/product');
        $again = $client->get('/product');

        expect($fresh->body())->toBe('New name (render 2)')
            ->and($again->body())->toBe('New name (render 2)');
    },
);
