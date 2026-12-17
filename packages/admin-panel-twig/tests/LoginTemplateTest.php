<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Discovery\CachedDiscovery;
use Marko\Core\Module\ModuleRepository;
use Marko\Core\Module\ModuleRepositoryInterface;
use Marko\Validation\Validation\ValidationErrors;
use Marko\View\Discovery\ViewProviderCacheContributor;
use Marko\View\TemplateResolverInterface;
use Marko\View\Twig\ModuleLoader;
use Marko\View\Twig\TwigView;
use Marko\View\ViewDataMerger;
use Twig\Environment;

/**
 * Render the real login template through the real Twig engine, with strict variables as the driver runs it.
 *
 * @param array<string, mixed> $data
 */
function renderAdminTwigLogin(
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

    $template = __DIR__ . '/../resources/views/auth/login.twig';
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
        ->renderToString('admin-panel::auth/login', ['loginUrl' => '/admin/login'] + $data);
}

describe('login template', function (): void {
    it('shows the expired token message', function (): void {
        $html = renderAdminTwigLogin([
            'errors' => new ValidationErrors(['_token' => ['Session <b>expired</b>.']]),
        ]);

        expect(substr_count($html, 'class="login-error"'))->toBe(1)
            ->and($html)
            ->toContain('Session &lt;b&gt;expired&lt;/b&gt;.')
            ->not->toContain('<b>expired</b>');
    });

    it('renders without errors', function (): void {
        expect(renderAdminTwigLogin([]))->not->toContain('login-error')
            ->and(renderAdminTwigLogin(['errors' => new ValidationErrors()]))->not->toContain('login-error');
    });
});
