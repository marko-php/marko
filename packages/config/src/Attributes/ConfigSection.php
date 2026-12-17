<?php

declare(strict_types=1);

namespace Marko\Config\Attributes;

use Attribute;
use Marko\Config\ConfigHydrator;
use Marko\Config\Exceptions\ConfigException;
use Marko\Core\Container\BuildsInstanceInterface;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Exceptions\InvalidDurationException;
use Psr\Container\ContainerExceptionInterface;

/**
 * Marks a class as the typed object of a config section.
 *
 * The name is a dotted prefix ('cors', 'mail.smtp').
 */
#[Attribute(Attribute::TARGET_CLASS)]
readonly class ConfigSection implements BuildsInstanceInterface
{
    public function __construct(
        public ?string $name = null,
    ) {}

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     *
     * @throws ConfigException|InvalidDurationException|ContainerExceptionInterface
     */
    public function build(
        string $class,
        ContainerInterface $container,
    ): object {
        return $container->get(ConfigHydrator::class)->hydrate($class);
    }
}
