<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Discovery\CachedDiscovery;
use Marko\Core\Module\ModuleRepository;
use Marko\Core\Module\ModuleRepositoryInterface;
use Marko\View\Discovery\ViewProviderCacheContributor;
use Marko\View\TemplateResolverInterface;
use Marko\View\Twig\ModuleLoader;
use Marko\View\Twig\TwigView;
use Marko\View\ViewDataMerger;
use Twig\Environment;

/**
 * Render the real flash partial through the real Twig engine, with strict variables as the driver runs it.
 *
 * @param array<string, mixed> $data
 */
function renderAdminTwigFlash(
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

    $template = __DIR__ . '/../resources/views/partials/flash.twig';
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

    $twig = new Environment(new ModuleLoader($resolver), [
        'autoescape' => 'html',
        'strict_variables' => true,
    ]);

    return new TwigView($twig, $container->get(ViewDataMerger::class))
        ->renderToString('admin-panel::partials/flash', $data);
}

describe('flash template', function (): void {
    it('prints each message of each flash type', function (): void {
        $html = renderAdminTwigFlash([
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
        $html = renderAdminTwigFlash([
            'flashMessages' => ['error' => 'Could <b>not</b> save.'],
        ]);

        expect(substr_count($html, 'class="flash-message flash-'))->toBe(1)
            ->and($html)
            ->toContain('class="flash-message flash-error" role="alert"')
            ->toContain('Could &lt;b&gt;not&lt;/b&gt; save.');
    });

    it('prints nothing without flash messages', function (): void {
        expect(trim(renderAdminTwigFlash(['flashMessages' => []])))->toBeEmpty()
            ->and(trim(renderAdminTwigFlash(['flashMessages' => ['success' => []]])))->toBeEmpty();
    });
});
