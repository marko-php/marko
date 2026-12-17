<?php

declare(strict_types=1);

use Latte\Engine;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Discovery\CachedDiscovery;
use Marko\Core\Module\ModuleRepository;
use Marko\Core\Module\ModuleRepositoryInterface;
use Marko\View\Discovery\ViewProviderCacheContributor;
use Marko\View\Latte\LatteView;
use Marko\View\Latte\ModuleLoader;
use Marko\View\TemplateResolverInterface;
use Marko\View\ViewDataMerger;

/**
 * Render the real flash partial through the real Latte engine.
 *
 * @param array<string, mixed> $data
 */
function renderAdminLatteFlash(
    array $data,
): string {
    $container = new Container();
    $container->instance(ContainerInterface::class, $container);
    $container->instance(ModuleRepositoryInterface::class, new ModuleRepository([]));
    $container->instance(CachedDiscovery::class, new CachedDiscovery([
        ViewProviderCacheContributor::KEY => [
            'template_functions' => [],
            'view_data' => [],
        ],
    ]));

    $template = __DIR__ . '/../resources/views/partials/flash.latte';
    $resolver = new readonly class ($template) implements TemplateResolverInterface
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

    $engine = new Engine();
    $engine->setLoader(new ModuleLoader($resolver));

    return new LatteView($engine, $container->get(ViewDataMerger::class))
        ->renderToString('admin-panel::partials/flash', $data);
}

describe('flash template', function (): void {
    it('prints each message of each flash type', function (): void {
        $html = renderAdminLatteFlash([
            'flashMessages' => [
                'success' => ['Saved <b>one</b>.', 'Saved two.'],
                'info' => ['Heads up.'],
            ],
        ]);

        expect(substr_count($html, 'class="flash-message flash-'))->toBe(3)
            ->and($html)
            ->toContain('class="flash-messages"')
            ->toContain('class="flash-message flash-success" role="alert"')
            ->toContain('class="flash-message flash-info" role="alert"')
            ->toContain('Saved &lt;b&gt;one&lt;/b&gt;.')
            ->toContain('Saved two.')
            ->toContain('Heads up.')
            ->not->toContain('<b>one</b>')
            ->and(strpos($html, 'Saved two.'))->toBeLessThan(strpos($html, 'Heads up.'));
    });

    it('prints a flash type that holds one string', function (): void {
        $html = renderAdminLatteFlash([
            'flashMessages' => ['error' => 'Could <b>not</b> save.'],
        ]);

        expect(substr_count($html, 'class="flash-message flash-'))->toBe(1)
            ->and($html)
            ->toContain('class="flash-message flash-error" role="alert"')
            ->toContain('Could &lt;b&gt;not&lt;/b&gt; save.');
    });

    it('prints nothing without flash messages', function (): void {
        expect(trim(renderAdminLatteFlash(['flashMessages' => []])))->toBeEmpty()
            ->and(trim(renderAdminLatteFlash(['flashMessages' => ['success' => []]])))->toBeEmpty();
    });
});
