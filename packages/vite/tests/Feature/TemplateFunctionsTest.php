<?php

declare(strict_types=1);

use Latte\Engine;
use Marko\Config\ConfigRepository;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Discovery\CachedDiscovery;
use Marko\Core\Module\ModuleRepository;
use Marko\Core\Module\ModuleRepositoryInterface;
use Marko\Core\Path\ProjectPaths;
use Marko\View\Discovery\ViewProviderCacheContributor;
use Marko\View\Latte\Extensions\TemplateFunctionExtension as LatteTemplateFunctionExtension;
use Marko\View\Latte\LatteView;
use Marko\View\Latte\ModuleLoader as LatteModuleLoader;
use Marko\View\TemplateResolverInterface;
use Marko\View\Twig\ModuleLoader as TwigModuleLoader;
use Marko\View\Twig\TemplateFunctionExtension as TwigTemplateFunctionExtension;
use Marko\View\Twig\TwigView;
use Marko\View\ViewDataMerger;
use Marko\View\ViewInterface;
use Marko\Vite\View\ViteFunctionProvider;
use Marko\Vite\Vite;
use Twig\Environment;

/**
 * The container a cached boot builds once marko/vite's provider is discovered.
 * Dev mode, so no manifest is needed.
 */
function viteTemplateContainer(): Container
{
    $container = new Container();
    $container->instance(ContainerInterface::class, $container);
    $container->instance(ModuleRepositoryInterface::class, new ModuleRepository([]));
    $container->instance(CachedDiscovery::class, new CachedDiscovery([
        ViewProviderCacheContributor::KEY => [
            'template_functions' => [ViteFunctionProvider::class],
            'view_data' => [],
        ],
    ]));
    $container->instance(Vite::class, new Vite(
        new ConfigRepository([
            'vite' => [
                'entry' => 'app.js',
                'build_directory' => 'build',
                'manifest_filename' => '.vite/manifest.json',
                'dev_server_url' => 'http://localhost:5173',
                'dev_server_stylesheets' => [],
                'use_dev_server' => true,
            ],
        ]),
        new ProjectPaths(sys_get_temp_dir()),
    ));

    return $container;
}

function viteTemplateResolver(
    string $template,
    string $extension,
): TemplateResolverInterface {
    $path = sys_get_temp_dir() . '/marko-vite-' . bin2hex(random_bytes(8)) . ".$extension";
    file_put_contents($path, $template);

    return new readonly class ($path) implements TemplateResolverInterface
    {
        public function __construct(
            private string $path,
        ) {}

        public function resolve(
            string $template,
        ): string {
            return $this->path;
        }

        public function getSearchedPaths(
            string $template,
        ): array {
            return [$this->path];
        }

        public function all(): array
        {
            return [];
        }
    };
}

/**
 * @param array<string, string> $templates engine => template source
 * @return array<string, ViewInterface>
 */
function viteTemplateViews(
    array $templates,
): array {
    $container = viteTemplateContainer();

    $latte = new Engine();
    $latte->setLoader(new LatteModuleLoader(viteTemplateResolver($templates['latte'], 'latte')));
    $latte->addExtension($container->get(LatteTemplateFunctionExtension::class));

    $twig = new Environment(
        new TwigModuleLoader(viteTemplateResolver($templates['twig'], 'twig')),
        ['autoescape' => 'html'],
    );
    $twig->addExtension($container->get(TwigTemplateFunctionExtension::class));

    return [
        'latte' => new LatteView($latte, $container->get(ViewDataMerger::class)),
        'twig' => new TwigView($twig, $container->get(ViewDataMerger::class)),
    ];
}

describe('marko/vite template functions', function (): void {
    it('renders the tags of several entries unescaped with vite()', function (string $engine): void {
        $views = viteTemplateViews([
            'latte' => '{vite("app.js", "admin.js")}',
            'twig' => '{{ vite("app.js", "admin.js") }}',
        ]);

        expect($views[$engine]->renderToString('vite::page'))->toBe(implode("\n", [
            '<script type="module" src="http://localhost:5173/@vite/client"></script>',
            '<script type="module" src="http://localhost:5173/app.js"></script>',
            '<script type="module" src="http://localhost:5173/admin.js"></script>',
        ]));
    })->with(['latte', 'twig']);

    it('renders the tags of the configured entry with vite() without arguments', function (string $engine): void {
        $views = viteTemplateViews([
            'latte' => '{vite()}',
            'twig' => '{{ vite() }}',
        ]);

        expect($views[$engine]->renderToString('vite::page'))->toBe(implode("\n", [
            '<script type="module" src="http://localhost:5173/@vite/client"></script>',
            '<script type="module" src="http://localhost:5173/app.js"></script>',
        ]));
    })->with(['latte', 'twig']);

    it('renders an escaped url with vite_asset()', function (string $engine): void {
        $views = viteTemplateViews([
            'latte' => '{vite_asset("img/a&b.svg")}',
            'twig' => '{{ vite_asset("img/a&b.svg") }}',
        ]);

        expect($views[$engine]->renderToString('vite::page'))
            ->toBe('http://localhost:5173/img/a&amp;b.svg');
    })->with(['latte', 'twig']);

    it('renders the preload tag unescaped with vite_preload()', function (string $engine): void {
        $views = viteTemplateViews([
            'latte' => '{vite_preload("fonts/a.woff2", "font")}',
            'twig' => '{{ vite_preload("fonts/a.woff2", "font") }}',
        ]);

        expect($views[$engine]->renderToString('vite::page'))
            ->toBe('<link rel="preload" href="http://localhost:5173/fonts/a.woff2" as="font" crossorigin>');
    })->with(['latte', 'twig']);
});
