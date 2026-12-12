<?php

declare(strict_types=1);

use Marko\AdminAuth\Entity\AdminUser;
use Marko\Core\Discovery\ClassFileParser;
use Marko\Database\Entity\EntityDiscovery;
use Marko\Database\Entity\EntityMetadataFactory;
use Marko\Media\Entity\Media;
use Marko\Webhook\Entity\WebhookAttempt;

/**
 * Every entity class the packages in this repository ship.
 *
 * @return array<class-string>
 */
function shippedEntityClasses(): array
{
    $discovery = new EntityDiscovery(new ClassFileParser());
    $entities = [];

    foreach (glob(dirname(__DIR__) . '/packages/*/src/Entity', GLOB_ONLYDIR) ?: [] as $directory) {
        array_push($entities, ...$discovery->discoverInPath($directory));
    }

    return $entities;
}

it('parses every shipped entity', function (): void {
    $entities = shippedEntityClasses();
    $factory = new EntityMetadataFactory();

    foreach ($entities as $entity) {
        // A failure names the entity and the property in the exception message
        expect($factory->parse($entity)->entityClass)->toBe($entity);
    }

    expect($entities)
        ->toContain(Media::class)
        ->toContain(AdminUser::class)
        ->toContain(WebhookAttempt::class);
});
