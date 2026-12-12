<?php

declare(strict_types=1);

namespace Marko\DevServer\Detection;

use Marko\Amphp\Command\MessageHandlerInterface;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Container\ContainerInterface;
use Marko\PubSub\SubscriberInterface;

readonly class PubSubDetector
{
    public function __construct(
        private ContainerInterface $container,
        private ConfigRepositoryInterface $config,
    ) {}

    /**
     * The command that runs the listener, or null when the app cannot run it: pubsub:listen exits with an
     * error without a driver, a message handler and a channel, which would roll back marko up.
     *
     * @throws ConfigNotFoundException
     */
    public function detect(): ?string
    {
        if (
            $this->container->has(SubscriberInterface::class)
            && $this->container->has(MessageHandlerInterface::class)
            && $this->config->has('amphp.channels')
            && $this->config->getArray('amphp.channels') !== []
        ) {
            return 'marko pubsub:listen';
        }

        return null;
    }
}
