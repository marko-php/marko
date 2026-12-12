<?php

declare(strict_types=1);

namespace Marko\Queue;

use AllowDynamicProperties;
use Marko\Core\Container\ContainerInterface;
use Marko\Queue\Exceptions\SerializationException;
use Psr\Container\ContainerExceptionInterface;

/*
 * A payload stored by 0.16 holds the removed container and jobEnvelope properties. Without this attribute
 * PHP reports a deprecation for each of them when such a job is unserialized.
 */
#[AllowDynamicProperties]
class AsyncObserverJob extends Job
{
    public function __construct(
        public readonly string $observerClass,
        public readonly string $eventData,
    ) {}

    /**
     * Execute the async observer job.
     *
     * Verifies and unwraps the HMAC-signed eventData before unserializing it, then gets the observer
     * from the container by class name and invokes its handle() method with the event.
     *
     * @throws ContainerExceptionInterface|SerializationException
     */
    public function handle(
        ContainerInterface $container,
        JobEnvelope $jobEnvelope,
    ): void {
        $event = unserialize($jobEnvelope->verifyAndUnwrap($this->eventData));

        $observer = $container->get($this->observerClass);
        $observer->handle($event);
    }
}
