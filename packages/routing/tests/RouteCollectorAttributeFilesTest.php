<?php

declare(strict_types=1);

use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Discovery\ClassFileParser;
use Marko\Core\Discovery\ParsedFiles;
use Marko\Core\Module\ModuleManifest;
use Marko\Routing\RouteCollector;
use Marko\Routing\RouteDefinition;

it('finds the inherited routes of a controller whose own file holds no attribute', function (): void {
    $id = bin2hex(random_bytes(8));
    $namespace = "AttributeFiles$id";
    $base = sys_get_temp_dir() . "/marko-attribute-routes-$id";
    mkdir("$base/src", 0755, true);

    $traitFile = "$base/src/ListsPosts.php";
    $controllerFile = "$base/src/PostController.php";
    file_put_contents($traitFile, <<<PHP
        <?php

        namespace $namespace;

        use Marko\Routing\Attributes\Get;

        trait ListsPosts
        {
            #[Get('/attribute-files/posts')]
            public function index(): void {}
        }
        PHP);
    file_put_contents($controllerFile, <<<PHP
        <?php

        namespace $namespace;

        class PostController
        {
            use ListsPosts;
        }
        PHP);

    try {
        // The walk has no order, and nothing autoloads this namespace
        require_once $traitFile;
        ParsedFiles::clear();

        $routes = new RouteCollector(new PreferenceRegistry(), new ClassFileParser())
            ->collect([new ModuleManifest('acme/posts', '1.0.0', path: $base)]);

        expect(array_map(
            fn (RouteDefinition $route): array => [$route->path, $route->controller, $route->action],
            array_values($routes->all()),
        ))->toBe([['/attribute-files/posts', "$namespace\\PostController", 'index']]);
    } finally {
        ParsedFiles::clear();
        unlink($traitFile);
        unlink($controllerFile);
        rmdir("$base/src");
        rmdir($base);
    }
});
