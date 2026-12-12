<?php

declare(strict_types=1);

namespace Marko\Layout\Tests\Feature;

use Marko\Core\Application;
use Marko\Testing\Http\TestClient;

/**
 * A project whose vendor/marko/* link to this monorepo, with one app module that has a page
 * controller, four layout components and a plugin on ComponentCollectorInterface whose body
 * the test passes in.
 *
 * @return array{base: string, namespace: string}
 */
function collectorPluginProject(
    string $pluginBody = '',
): array {
    $root = dirname(__DIR__, 4);
    $id = bin2hex(random_bytes(6));
    $namespace = "CollectorPlugin$id";
    $base = sys_get_temp_dir() . "/marko-collector-plugin-$id";
    $src = "$base/app/shop/src";
    $views = "$base/app/shop/resources/views";

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/modules", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir($src, 0755, true);
    mkdir($views, 0755, true);

    foreach (['clock', 'config', 'core', 'routing', 'view', 'view-latte', 'layout'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents("$base/app/shop/composer.json", json_encode([
        'name' => 'app/shop',
        'require' => ['marko/layout' => '*'],
        'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
        'extra' => ['marko' => ['module' => true]],
    ]));

    $templates = [
        'shell' => '<main>{slot content/}</main><aside>{slot sidebar/}</aside>',
        'promo' => 'PROMO',
        'other' => 'OTHER',
        'filters' => 'FILTERS',
    ];

    foreach ($templates as $name => $template) {
        file_put_contents("$views/$name.latte", $template);
    }

    $components = [
        'Shell' => "template: 'shop::shell', slots: ['content', 'sidebar']",
        'Promo' => "template: 'shop::promo', slot: 'content', sortOrder: 1",
        'Other' => "template: 'shop::other', slot: 'content', sortOrder: 2",
        'Filters' => "template: 'shop::filters', slot: 'sidebar', sortOrder: 15",
    ];

    foreach ($components as $class => $arguments) {
        file_put_contents("$src/$class.php", str_replace(
            ['__NAMESPACE__', '__ARGUMENTS__', '__CLASS__'],
            [$namespace, $arguments, $class],
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace __NAMESPACE__;

                use Marko\Layout\Attributes\Component;

                #[Component(__ARGUMENTS__)]
                class __CLASS__ {}
                PHP,
        ));
    }

    file_put_contents("$src/PageController.php", str_replace('__NAMESPACE__', $namespace, <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace __NAMESPACE__;

        use Marko\Layout\Attributes\Layout;
        use Marko\Routing\Attributes\Get;

        #[Layout(component: Shell::class)]
        class PageController
        {
            #[Get('/x')]
            public function show(): void {}
        }
        PHP));
    file_put_contents("$src/CustomizeLayoutPlugin.php", str_replace(
        ['__NAMESPACE__', '__BODY__'],
        [$namespace, $pluginBody],
        <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace __NAMESPACE__;

            use Marko\Core\Attributes\After;
            use Marko\Core\Attributes\Plugin;
            use Marko\Layout\ComponentCollection;
            use Marko\Layout\ComponentCollectorInterface;

            #[Plugin(target: ComponentCollectorInterface::class)]
            class CustomizeLayoutPlugin
            {
                public static int $calls = 0;

                /** @noinspection PhpUnused - Invoked via reflection */
                #[After]
                public function collect(
                    ComponentCollection $result,
                ): ComponentCollection {
                    self::$calls++;
                    __BODY__

                    return $result;
                }
            }
            PHP,
    ));

    return ['base' => $base, 'namespace' => $namespace];
}

/**
 * Delete a project built by collectorPluginProject(). Symlinks are unlinked, never followed.
 */
function collectorPluginCleanup(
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
            collectorPluginCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('A plugin on ComponentCollectorInterface', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $_ENV['APP_ENV'] = 'production';
        $this->base = null;
    });

    afterEach(function (): void {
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
            collectorPluginCleanup($this->base);
        }
    });

    it('runs the plugin once per page', function (): void {
        ['base' => $this->base, 'namespace' => $namespace] = collectorPluginProject();

        $plugin = "$namespace\\CustomizeLayoutPlugin";

        $response = TestClient::forApplication(Application::boot($this->base))->get('/x');

        expect($response->status())->toBe(200)
            ->and($plugin::$calls)->toBe(1);
    });

    it('applies an after plugin on ComponentCollectorInterface to the rendered page', function (): void {
        ['base' => $this->base] = collectorPluginProject(<<<'PHP'
            $result->remove(Other::class);
                    $result->move(Promo::class, 'sidebar', newSortOrder: 5);
            PHP);

        $response = TestClient::forApplication(Application::boot($this->base))->get('/x');

        expect($response->status())->toBe(200)
            ->and($response->body())->toBe('<main></main><aside>PROMOFILTERS</aside>');
    });

    it('lets a plugin move a component to another slot', function (): void {
        ['base' => $this->base] = collectorPluginProject(
            '$result->move(Promo::class, \'sidebar\', newSortOrder: $result->get(Promo::class)->sortOrder + 10);',
        );

        $response = TestClient::forApplication(Application::boot($this->base))->get('/x');

        expect($response->status())->toBe(200)
            ->and($response->body())->toBe('<main>OTHER</main><aside>PROMOFILTERS</aside>');
    });

    it('lets a plugin remove a component', function (): void {
        ['base' => $this->base] = collectorPluginProject('$result->remove(Promo::class);');

        $response = TestClient::forApplication(Application::boot($this->base))->get('/x');

        expect($response->status())->toBe(200)
            ->and($response->body())->toBe('<main>OTHER</main><aside>FILTERS</aside>');
    });
});
