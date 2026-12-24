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
 * Every template function supplied by the discovered providers.
 *
 * Engine adapters read all() once, when they build the engine, and register
 * each function with it. Providers are resolved through the container, so a
 * Preference on a provider replaces its functions. The list is kept until
 * reset().
 */
class TemplateFunctionRegistry implements ResettableInterface
{
    /** @var list<TemplateFunction>|null */
    private ?array $functions = null;

    public function __construct(
        private readonly ContainerInterface $container,
        private readonly DiscoveredViewProviders $discoveredViewProviders,
    ) {}

    /**
     * Two providers registering the same function name is an error.
     *
     * @return list<TemplateFunction>
     * @throws ViewProviderException|DiscoveryCacheException|ContainerExceptionInterface|NotFoundExceptionInterface
     */
    public function all(): array
    {
        if ($this->functions !== null) {
            return $this->functions;
        }

        /** @var array<string, string> $owners function name => provider class */
        $owners = [];
        $functions = [];

        foreach ($this->discoveredViewProviders->classes()->templateFunctionProviders as $providerClass) {
            /** @var TemplateFunctionProviderInterface $provider */
            $provider = $this->container->get($providerClass);

            foreach ($provider->functions() as $function) {
                if (isset($owners[$function->name])) {
                    throw ViewProviderException::duplicateFunction(
                        name: $function->name,
                        firstProvider: $owners[$function->name],
                        secondProvider: $providerClass,
                    );
                }

                $owners[$function->name] = $providerClass;
                $functions[] = $function;
            }
        }

        return $this->functions = $functions;
    }

    /**
     * Forget the built functions, so the engine of a later request gets them
     * from providers resolved again. The discovered class list stays.
     */
    #[Override]
    public function reset(): void
    {
        $this->functions = null;
    }
}
