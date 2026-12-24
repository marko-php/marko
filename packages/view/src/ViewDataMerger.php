<?php

declare(strict_types=1);

namespace Marko\View;

use Marko\Core\Container\ContainerInterface;
use Marko\Core\Contracts\ResettableInterface;
use Marko\Core\Exceptions\DiscoveryCacheException;
use Marko\View\Discovery\DiscoveredViewProviders;
use Marko\View\Exceptions\ViewProviderException;
use Override;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

/**
 * Merges the shared data of every discovered view data provider into a render.
 *
 * Every view driver calls merge() before rendering, so shared variables work
 * the same in every engine. Providers are resolved once and kept until
 * reset(); their data() is called on every render.
 */
class ViewDataMerger implements ResettableInterface
{
    /** @var array<string, ViewDataProviderInterface>|null provider instances keyed by discovered class */
    private ?array $providers = null;

    public function __construct(
        private readonly ContainerInterface $container,
        private readonly DiscoveredViewProviders $discoveredViewProviders,
    ) {}

    /**
     * Add the provider data to the render data. Data passed to render() wins over provider data.
     * Two providers supplying the same key is an error.
     *
     * @param array<string, mixed> $data Data passed to render()
     * @return array<string, mixed>
     * @throws ViewProviderException|DiscoveryCacheException|ContainerExceptionInterface|NotFoundExceptionInterface
     */
    public function merge(
        array $data,
    ): array {
        /** @var array<string, string> $owners data key => provider class */
        $owners = [];
        $shared = [];

        foreach ($this->resolvedProviders() as $providerClass => $provider) {
            foreach ($provider->data() as $key => $value) {
                if (isset($owners[$key])) {
                    throw ViewProviderException::duplicateDataKey(
                        key: (string) $key,
                        firstProvider: $owners[$key],
                        secondProvider: $providerClass,
                    );
                }

                $owners[$key] = $providerClass;
                $shared[$key] = $value;
            }
        }

        return array_replace($shared, $data);
    }

    /**
     * Forget the built providers, so the next render resolves them from the
     * container again. The discovered class list stays.
     */
    #[Override]
    public function reset(): void
    {
        $this->providers = null;
    }

    /**
     * @return array<string, ViewDataProviderInterface>
     * @throws DiscoveryCacheException|ViewProviderException|ContainerExceptionInterface|NotFoundExceptionInterface
     */
    private function resolvedProviders(): array
    {
        if ($this->providers === null) {
            $providers = [];

            foreach ($this->discoveredViewProviders->classes()->viewDataProviders as $providerClass) {
                /** @var ViewDataProviderInterface $provider */
                $provider = $this->container->get($providerClass);
                $providers[$providerClass] = $provider;
            }

            $this->providers = $providers;
        }

        return $this->providers;
    }
}
