<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Discovery\CachedDiscovery;
use Marko\Core\Exceptions\BindingException;
use Marko\Core\Module\ModuleRepository;
use Marko\Core\Module\ModuleRepositoryInterface;
use Marko\Core\RequestStateResetter;
use Marko\View\Discovery\ViewProviderCacheContributor;
use Marko\View\Exceptions\ViewProviderException;
use Marko\View\Tests\Fixtures\ConflictingDataProvider;
use Marko\View\Tests\Fixtures\SiteDataProvider;
use Marko\View\ViewDataMerger;
use Marko\View\ViewDataProviderInterface;

/**
 * @param list<class-string> $dataProviders
 */
function viewDataMergerContainer(
    array $dataProviders,
): Container {
    $container = new Container();
    $container->instance(ContainerInterface::class, $container);
    $container->instance(ModuleRepositoryInterface::class, new ModuleRepository([]));
    $container->instance(CachedDiscovery::class, new CachedDiscovery([
        ViewProviderCacheContributor::KEY => [
            'template_functions' => [],
            'view_data' => $dataProviders,
        ],
    ]));

    return $container;
}

class ResetDataDependency {}

readonly class ResetDataProvider implements ViewDataProviderInterface
{
    public function __construct(
        private ResetDataDependency $dependency,
    ) {}

    public function data(): array
    {
        return ['dependency' => $this->dependency];
    }
}

interface LateDataDependencyInterface {}

readonly class LateDataProvider implements ViewDataProviderInterface
{
    public function __construct(
        private LateDataDependencyInterface $lateDataDependency,
    ) {}

    public function data(): array
    {
        return ['late' => $this->lateDataDependency];
    }
}

describe('ViewDataMerger', function (): void {
    it('resolves every view data provider again after one failed to build', function (): void {
        $container = viewDataMergerContainer([SiteDataProvider::class, LateDataProvider::class]);
        $merger = $container->get(ViewDataMerger::class);
        $dependency = new class () implements LateDataDependencyInterface {};

        expect(fn () => $merger->merge([]))->toThrow(BindingException::class);

        $container->instance(LateDataDependencyInterface::class, $dependency);

        expect($merger->merge([]))->toBe([
            'siteName' => 'Marko',
            'tagline' => 'Modular PHP',
            'late' => $dependency,
        ]);
    });

    it('adds every provider value to the render data', function (): void {
        $merger = viewDataMergerContainer([SiteDataProvider::class])->get(ViewDataMerger::class);

        expect($merger->merge(['title' => 'Home']))->toBe([
            'siteName' => 'Marko',
            'tagline' => 'Modular PHP',
            'title' => 'Home',
        ]);
    });

    it('lets data passed to render win over provider data', function (): void {
        $merger = viewDataMergerContainer([SiteDataProvider::class])->get(ViewDataMerger::class);

        expect($merger->merge(['siteName' => 'Explicit']))->toMatchArray([
            'siteName' => 'Explicit',
            'tagline' => 'Modular PHP',
        ]);
    });

    it('returns the render data unchanged when no provider is discovered', function (): void {
        $merger = viewDataMergerContainer([])->get(ViewDataMerger::class);

        expect($merger->merge(['title' => 'Home']))->toBe(['title' => 'Home']);
    });

    it('asks providers for their data on every render', function (): void {
        $provider = new SiteDataProvider();
        $container = viewDataMergerContainer([SiteDataProvider::class]);
        $container->instance(SiteDataProvider::class, $provider);
        $merger = $container->get(ViewDataMerger::class);

        $merger->merge([]);
        $merger->merge([]);

        expect($provider->calls)->toBe(2);
    });

    it('resolves the view data providers from the container again after a reset', function (): void {
        $container = viewDataMergerContainer([ResetDataProvider::class]);
        $container->singleton(ViewDataMerger::class);
        $first = new ResetDataDependency();
        $second = new ResetDataDependency();

        $container->instance(ResetDataDependency::class, $first);
        $merger = $container->get(ViewDataMerger::class);

        expect($merger->merge([])['dependency'])->toBe($first);

        $container->instance(ResetDataDependency::class, $second);
        new RequestStateResetter($container)->reset();

        expect($merger->merge([])['dependency'])->toBe($second);
    });

    it('throws naming both providers when two supply the same key', function (): void {
        viewDataMergerContainer([SiteDataProvider::class, ConflictingDataProvider::class])
            ->get(ViewDataMerger::class)
            ->merge([]);
    })->throws(
        ViewProviderException::class,
        "View data key 'siteName' is supplied by both " . SiteDataProvider::class
            . ' and ' . ConflictingDataProvider::class,
    );
});
